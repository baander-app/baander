#include "desktop/pending_logouts.h"

#include "core/secure_file.h"
#include "desktop/desktop_auth_store.h"
#include "desktop/desktop_error.h"

#include <QDir>
#include <QFile>
#include <QJsonDocument>
#include <QJsonObject>
#include <QRandomGenerator>

#include <algorithm>
#include <chrono>
#include <utility>

namespace baander::desktop {

namespace {

using namespace std::chrono_literals;

constexpr qsizetype kLimit = 20;
constexpr auto kRequestTimeout = 10s;
constexpr int kFirstDelayMs = 2'000;
constexpr int kMaxDelayMs = 300'000;

} // namespace

PendingLogouts::PendingLogouts(QString directory, core::KeyStorage &keys, QObject *parent)
    : QObject(parent)
    , directory_(std::move(directory))
    , keys_(keys)
{
    // A followed redirect would carry the refresh token to whatever address the answer names.
    network_.setRedirectPolicy(QNetworkRequest::ManualRedirectPolicy);
    network_.setTransferTimeout(kRequestTimeout);
    retry_.setSingleShot(true);
    connect(&retry_, &QTimer::timeout, this, &PendingLogouts::startPass);
}

PendingLogouts::~PendingLogouts() = default;

void PendingLogouts::add(PendingLogout logout)
{
    if (!save(logout)) {
        logout.lastAttempt = true;
        unsaved_.append(std::move(logout));
    }
    deliver();
}

void PendingLogouts::deliver()
{
    delayMs_ = kFirstDelayMs;
    if (client_ != nullptr) passRequested_ = true;
    else startPass();
}

QString PendingLogouts::filePath(const PendingLogout &logout) const
{
    return QDir(directory_).filePath(logout.keyId + QStringLiteral(".json"));
}

bool PendingLogouts::save(const PendingLogout &logout) const
{
    const QJsonObject root{
        {QStringLiteral("createdAt"), logout.createdAt.toUTC().toString(Qt::ISODateWithMs)},
        {QStringLiteral("server"), logout.server.toString()},
        {QStringLiteral("keyId"), logout.keyId},
        {QStringLiteral("keyBackend"), core::keyBackendName(logout.keyBackend)},
        {QStringLiteral("tokens"), tokensToJson(logout.tokens)},
    };
    QString error;
    if (core::writePrivateFile(filePath(logout), QJsonDocument(root).toJson(QJsonDocument::Compact), true, &error)) {
        return true;
    }
    qWarning("Could not store a pending logout: %s", qPrintable(error));
    return false;
}

QList<PendingLogout> PendingLogouts::load() const
{
    QList<PendingLogout> logouts;
    const QFileInfoList files = QDir(directory_).entryInfoList({QStringLiteral("*.json")}, QDir::Files);
    for (const QFileInfo &file : files) {
        QString error;
        const auto contents = core::readPrivateFile(file.filePath(), &error);
        const QJsonObject root = QJsonDocument::fromJson(contents.value_or(QByteArray())).object();
        PendingLogout logout;
        logout.createdAt = QDateTime::fromString(root.value(QStringLiteral("createdAt")).toString(), Qt::ISODateWithMs);
        logout.server = QUrl(root.value(QStringLiteral("server")).toString());
        logout.keyId = root.value(QStringLiteral("keyId")).toString();
        logout.keyBackend = core::keyBackendFromName(root.value(QStringLiteral("keyBackend")).toString())
                                .value_or(core::KeyBackend::File);
        logout.tokens = tokensFromJson(root.value(QStringLiteral("tokens")).toObject());
        if (logout.keyId != file.completeBaseName() || logout.server.host().isEmpty()) {
            qWarning("Skipping an unreadable pending logout: %s", qPrintable(error.isEmpty() ? file.filePath() : error));
            continue;
        }
        logouts.append(std::move(logout));
    }
    std::ranges::sort(logouts, {}, &PendingLogout::createdAt);
    return logouts;
}

void PendingLogouts::remove(const PendingLogout &logout)
{
    QFile file(filePath(logout));
    if (file.exists() && !file.remove()) {
        qWarning("Could not remove a pending logout: %s", qPrintable(file.errorString()));
        return;
    }
    keys_.removeKey(logout.keyId, logout.keyBackend);
}

void PendingLogouts::startPass()
{
    retry_.stop();
    passRequested_ = false;
    kept_ = false;
    retryAfterMs_ = 0;
    queue_ = load();
    for (qsizetype i = 0; i < queue_.size() - kLimit; ++i) queue_[i].lastAttempt = true;
    queue_.append(std::exchange(unsaved_, {}));
    sendNext();
}

void PendingLogouts::sendNext()
{
    while (!queue_.isEmpty()) {
        current_ = queue_.takeFirst();
        const auto key = keys_.loadKey(current_.keyId, current_.keyBackend);
        // The client reports a proof it cannot sign the same way as a lost connection.
        if (!key || key->sign("logout").isEmpty()) {
            remove(current_);
            continue;
        }

        refused_ = false;
        client_ = new core::ApiClient(&network_, this);
        client_->setFirstPartyRefresh(true);
        client_->setBaseUrl(current_.server);
        client_->setDpopKey(key);
        client_->setTokens(current_.tokens);
        // Emitted before the waiting logout goes out, so a lost answer cannot leave a used refresh token behind.
        connect(client_, &core::ApiClient::tokensChanged, this, [this] {
            current_.tokens = client_->tokens();
            save(current_);
        });
        connect(client_, &core::ApiClient::refreshRejected, this, [this] { refused_ = true; });

        core::ApiRequest request;
        request.method = "POST";
        request.path = QStringLiteral("/api/auth/logout");
        client_->send(request, [this](const core::ApiResponse &response) { handleAnswer(response); });
        return;
    }

    if (passRequested_) {
        startPass();
    } else if (kept_) {
        const int delay = std::min(kMaxDelayMs, delayMs_ + QRandomGenerator::global()->bounded(delayMs_));
        delayMs_ = std::min(kMaxDelayMs, delayMs_ * 2);
        retry_.start(std::max(delay, retryAfterMs_));
    }
}

void PendingLogouts::handleAnswer(const core::ApiResponse &response)
{
    client_->deleteLater();
    client_ = nullptr;
    if (response.ok || refused_ || current_.lastAttempt) {
        remove(current_);
    } else {
        kept_ = true;
        const qint64 retryAfterMs = parseDesktopApiError(response).retryAfterSeconds * qint64(1000);
        retryAfterMs_ = std::max(retryAfterMs_, int(std::min<qint64>(kMaxDelayMs, retryAfterMs)));
    }
    sendNext();
}

} // namespace baander::desktop
