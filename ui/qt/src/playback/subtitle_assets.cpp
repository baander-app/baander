#include "playback/subtitle_assets.h"

#include <QJsonValue>
#include <QTimer>
#include <QUrl>
#include <QUrlQuery>

#include <algorithm>

namespace baander::playback {

namespace {

QString encoded(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

bool hexDigit(QChar character)
{
    const ushort value = character.unicode();
    return (value >= '0' && value <= '9') || (value >= 'a' && value <= 'f');
}

bool fontKey(const QString &key)
{
    if (key.size() < 2 || !key.startsWith(QLatin1Char('f'))) return false;
    for (int i = 1; i < key.size(); ++i) {
        if (!key.at(i).isDigit()) return false;
    }
    return true;
}

qint64 signedExpiryMs(const QString &url)
{
    const QUrl parsed(url, QUrl::StrictMode);
    if (!parsed.isValid()) return 0;
    const QUrlQuery query(parsed);
    bool ok = false;
    const qint64 seconds = query.queryItemValue(QStringLiteral("exp")).toLongLong(&ok);
    return ok && seconds > 0 ? (seconds + 1) * 1000 : 0;
}

} // namespace

std::optional<SubtitleAssetGrant> parseSubtitleAssetGrant(const QJsonObject &json, QString *error)
{
    const auto setError = [error](const QString &message) {
        if (error != nullptr) *error = message;
    };
    const QJsonValue url = json.value(QStringLiteral("url"));
    const QJsonValue revision = json.value(QStringLiteral("revision"));
    const QJsonValue sourceRevision = json.value(QStringLiteral("sourceRevision"));
    const QJsonValue format = json.value(QStringLiteral("format"));
    const QJsonValue mimeType = json.value(QStringLiteral("mimeType"));
    if (!url.isString() || url.toString().trimmed().isEmpty()
        || !revision.isString() || revision.toString().isEmpty()
        || !sourceRevision.isString() || sourceRevision.toString().isEmpty()
        || !format.isString()
        || (format.toString() != QStringLiteral("vtt")
            && format.toString() != QStringLiteral("ass")
            && format.toString() != QStringLiteral("font"))
        || !mimeType.isString()) {
        setError(QStringLiteral("Invalid subtitle asset grant."));
        return std::nullopt;
    }
    SubtitleAssetGrant grant;
    grant.valid = true;
    grant.url = url.toString();
    const QJsonValue sig = json.value(QStringLiteral("sig"));
    grant.sig = sig.isString() ? sig.toString() : QString();
    const QJsonValue exp = json.value(QStringLiteral("exp"));
    grant.expiresAtMs = exp.isDouble() ? qint64(exp.toDouble()) * 1000 : signedExpiryMs(grant.url);
    grant.revision = revision.toString();
    grant.sourceRevision = sourceRevision.toString();
    grant.format = format.toString();
    grant.mimeType = mimeType.toString();
    return grant;
}

bool isSidecarSubtitleKey(const QString &key)
{
    if (key.size() != 33 || !key.startsWith(QLatin1Char('x'))) return false;
    for (int i = 1; i < key.size(); ++i) {
        if (!hexDigit(key.at(i))) return false;
    }
    return true;
}

QString SubtitleAssetLoader::signPath(const QString &videoId, const QString &key, const QString &party)
{
    QString path = QStringLiteral("/api/videos/") + encoded(videoId)
        + QStringLiteral("/subtitle-assets/") + encoded(key) + QStringLiteral("/sign");
    if (!party.isEmpty()) path += QStringLiteral("?party=") + encoded(party);
    return path;
}

QString SubtitleAssetLoader::assetPath(const QString &videoId, const QString &key)
{
    return QStringLiteral("/api/videos/") + encoded(videoId)
        + QStringLiteral("/subtitle-assets/") + encoded(key);
}

SubtitleAssetLoader::SubtitleAssetLoader(core::ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void SubtitleAssetLoader::setApiClient(core::ApiClient *api)
{
    api_ = api;
}

void SubtitleAssetLoader::setRetryPolicy(int maxAttempts, int delayMs)
{
    maxAttempts_ = std::max(1, maxAttempts);
    retryDelayMs_ = std::max(0, delayMs);
}

void SubtitleAssetLoader::cancel()
{
    ++serial_;
}

QString SubtitleAssetLoader::failureMessage(Failure failure)
{
    switch (failure) {
    case Failure::Unavailable:
        return QStringLiteral("The selected subtitle is unavailable. Select another track.");
    case Failure::RevisionChanged:
        return QStringLiteral("The selected subtitle source changed. Select the track again.");
    case Failure::PendingTimeout:
        return QStringLiteral("Subtitle preparation timed out. Select the track to retry.");
    case Failure::Failed:
    case Failure::None:
        return QStringLiteral("Subtitle preparation failed. Select the track to retry.");
    }
    return QStringLiteral("Subtitle preparation failed. Select the track to retry.");
}

void SubtitleAssetLoader::load(const QString &videoId, const QString &key, const QString &party,
                               const QString &expectedRevision, const QStringList &fontKeys,
                               Callback callback)
{
    const int serial = ++serial_;
    auto state = std::make_shared<State>();
    state->videoId = videoId;
    state->key = key;
    state->party = party;
    state->expectedRevision = expectedRevision;
    state->fontKeys = fontKeys;
    state->callback = std::move(callback);

    if (api_ == nullptr) {
        failAsset(state, serial, Failure::Failed, 0);
        return;
    }
    if (videoId.isEmpty() || key.isEmpty()) {
        failAsset(state, serial, Failure::Unavailable, 0);
        return;
    }
    requestBytes(state, key, expectedRevision, QString(), false, 0, serial,
                 [this, state, serial](const QByteArray &bytes, const SubtitleAssetGrant &grant) {
        if (serial != serial_) return;
        if (grant.format != QStringLiteral("vtt") && grant.format != QStringLiteral("ass")) {
            failAsset(state, serial, Failure::Failed, 200);
            return;
        }
        state->result.bytes = bytes;
        state->result.format = grant.format;
        state->result.mimeType = grant.mimeType;
        state->result.revision = grant.revision;
        state->result.sourceRevision = grant.sourceRevision;
        fetchFonts(state, serial);
    }, [this, state, serial](Failure failure, int status) {
        failAsset(state, serial, failure, status);
    });
}

void SubtitleAssetLoader::failAsset(const std::shared_ptr<State> &state, int serial, Failure failure, int status)
{
    if (serial != serial_) return;
    state->result.ok = false;
    state->result.revisionChanged = failure == Failure::RevisionChanged;
    state->result.status = status;
    state->result.error = failureMessage(failure);
    if (state->callback) state->callback(state->result);
}

void SubtitleAssetLoader::fetchFonts(const std::shared_ptr<State> &state, int serial)
{
    if (serial != serial_) return;
    const bool authored = state->result.format == QStringLiteral("ass");
    if (!authored || state->fontIndex >= state->fontKeys.size()) {
        state->result.ok = true;
        if (state->callback) state->callback(state->result);
        return;
    }
    const QString key = state->fontKeys.at(state->fontIndex);
    if (!fontKey(key)) {
        failAsset(state, serial, Failure::RevisionChanged, 200);
        return;
    }
    requestBytes(state, key, QString(), state->result.sourceRevision, true, 0, serial,
                 [this, state, serial, key](const QByteArray &bytes, const SubtitleAssetGrant &grant) {
        if (serial != serial_) return;
        if (grant.format != QStringLiteral("font")) {
            failAsset(state, serial, Failure::Failed, 200);
            return;
        }
        state->result.fonts.append(SubtitleFontAsset{key, bytes, grant.mimeType});
        ++state->fontIndex;
        fetchFonts(state, serial);
    }, [this, state, serial](Failure failure, int status) {
        failAsset(state, serial, failure, status);
    });
}

void SubtitleAssetLoader::requestBytes(const std::shared_ptr<State> &state, const QString &key,
                                       const QString &expectedRevision, const QString &expectedSourceRevision,
                                       bool fontAsset, int attempt, int serial,
                                       const std::function<void(const QByteArray &, const SubtitleAssetGrant &)> &done,
                                       const std::function<void(Failure, int)> &failed)
{
    if (serial != serial_ || api_ == nullptr) return;
    QPointer<SubtitleAssetLoader> self(this);
    api_->postJson(signPath(state->videoId, key, state->party), QJsonObject{},
                   [self, state, key, expectedRevision, expectedSourceRevision, fontAsset,
                    attempt, serial, done, failed](const core::ApiResponse &response) {
        if (!self || serial != self->serial_) return;
        if (!response.ok) {
            if (response.status == 404) {
                failed(expectedRevision.isEmpty() && expectedSourceRevision.isEmpty()
                           ? Failure::Unavailable : Failure::RevisionChanged, response.status);
            } else {
                failed(Failure::Failed, response.status);
            }
            return;
        }
        if (!response.json.isObject()) {
            failed(Failure::Failed, response.status);
            return;
        }
        QString parseError;
        const auto grant = parseSubtitleAssetGrant(response.json.object(), &parseError);
        if (!grant || !grant->valid) {
            failed(Failure::Failed, response.status);
            return;
        }
        if (!expectedRevision.isEmpty() && grant->revision != expectedRevision) {
            failed(Failure::RevisionChanged, response.status);
            return;
        }
        if (!expectedSourceRevision.isEmpty() && grant->sourceRevision != expectedSourceRevision) {
            failed(Failure::RevisionChanged, response.status);
            return;
        }
        if (fontAsset && grant->format != QStringLiteral("font")) {
            failed(Failure::Failed, response.status);
            return;
        }
        QUrl url(grant->url);
        if (url.isRelative()) url = self->api_->baseUrl().resolved(url);
        if (!url.isValid() || url.isEmpty()) {
            failed(Failure::Failed, response.status);
            return;
        }
        core::ApiRequest request;
        request.method = "GET";
        request.path = url.toString();
        request.authenticated = false;
        request.dpop = false;
        self->api_->send(request, [self, state, key, expectedRevision, expectedSourceRevision, fontAsset,
                                   attempt, serial, done, failed, grant = *grant](const core::ApiResponse &answer) {
            if (!self || serial != self->serial_) return;
            if (answer.ok) {
                done(answer.body, grant);
                return;
            }
            if (answer.status == 503) {
                if (attempt + 1 < self->maxAttempts_) {
                    const int retrySerial = serial;
                    QTimer::singleShot(self->retryDelayMs_, self, [self, state, key, expectedRevision,
                                                                   expectedSourceRevision, fontAsset,
                                                                   attempt, retrySerial, serial, done, failed] {
                        if (!self || retrySerial != self->serial_ || serial != self->serial_) return;
                        self->requestBytes(state, key, expectedRevision, expectedSourceRevision, fontAsset,
                                           attempt + 1, serial, done, failed);
                    });
                    return;
                }
                failed(Failure::PendingTimeout, answer.status);
                return;
            }
            if (!expectedRevision.isEmpty() || !expectedSourceRevision.isEmpty()) {
                if (answer.status == 403 || answer.status == 404 || answer.status == 409 || answer.status == 410) {
                    failed(Failure::RevisionChanged, answer.status);
                    return;
                }
            }
            failed(Failure::Failed, answer.status);
        });
    });
}

} // namespace baander::playback
