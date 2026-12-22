#include "desktop/desktop_auth_store.h"

#include "core/secure_file.h"

#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QStandardPaths>

namespace baander::desktop {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString backendName(baander::core::KeyBackend backend)
{
    return baander::core::keyBackendName(backend);
}

baander::core::KeyBackend backendFromName(const QString &name)
{
    return baander::core::keyBackendFromName(name).value_or(baander::core::KeyBackend::File);
}

} // namespace

QJsonObject tokensToJson(const baander::core::TokenPair &tokens)
{
    return {
        {QStringLiteral("accessToken"), tokens.accessToken},
        {QStringLiteral("refreshToken"), tokens.refreshToken},
        {QStringLiteral("expiresAt"), tokens.expiresAt.toUTC().toString(Qt::ISODateWithMs)},
        {QStringLiteral("scope"), tokens.scope},
    };
}

baander::core::TokenPair tokensFromJson(const QJsonObject &json)
{
    baander::core::TokenPair tokens;
    tokens.accessToken = json.value(QStringLiteral("accessToken")).toString();
    tokens.refreshToken = json.value(QStringLiteral("refreshToken")).toString();
    tokens.expiresAt = QDateTime::fromString(json.value(QStringLiteral("expiresAt")).toString(), Qt::ISODateWithMs);
    tokens.scope = json.value(QStringLiteral("scope")).toString();
    return tokens;
}

DesktopAuthStore::DesktopAuthStore(QString directory)
    : directory_(directory.isEmpty()
                     ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)
                           + QStringLiteral("/desktop")
                     : std::move(directory))
{
}

QString DesktopAuthStore::sessionFilePath() const
{
    return QDir(directory_).filePath(QStringLiteral("session.json"));
}

bool DesktopAuthStore::exists() const
{
    return QFileInfo::exists(sessionFilePath());
}

bool DesktopAuthStore::load(DesktopPersistedSession &session, QString *error) const
{
    const QString path = sessionFilePath();
    if (!QFileInfo::exists(path)) {
        setError(error, {});
        return false;
    }
    QString readError;
    const auto contents = baander::core::readPrivateFile(path, &readError);
    if (!contents) {
        setError(error, readError);
        return false;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(*contents, &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        setError(error, QStringLiteral("The saved session file is malformed."));
        return false;
    }
    const QJsonObject root = document.object();
    DesktopPersistedSession loaded;
    loaded.keyId = root.value(QStringLiteral("keyId")).toString();
    loaded.keyBackend = backendFromName(root.value(QStringLiteral("keyBackend")).toString());
    loaded.tokens = tokensFromJson(root.value(QStringLiteral("tokens")).toObject());
    loaded.profile = root.value(QStringLiteral("profile")).toObject();
    loaded.nonce = root.value(QStringLiteral("nonce")).toString();
    if (loaded.keyId.isEmpty()
        || (loaded.tokens.accessToken.isEmpty() && loaded.tokens.refreshToken.isEmpty())) {
        setError(error, QStringLiteral("The saved session file does not hold a complete session."));
        return false;
    }
    session = loaded;
    setError(error, {});
    return true;
}

bool DesktopAuthStore::save(const DesktopPersistedSession &session, QString *error) const
{
    const QJsonObject root{
        {QStringLiteral("keyId"), session.keyId},
        {QStringLiteral("keyBackend"), backendName(session.keyBackend)},
        {QStringLiteral("tokens"), tokensToJson(session.tokens)},
        {QStringLiteral("profile"), session.profile},
        {QStringLiteral("nonce"), session.nonce},
    };
    return baander::core::writePrivateFile(
        sessionFilePath(), QJsonDocument(root).toJson(QJsonDocument::Compact), true, error);
}

bool DesktopAuthStore::clear(QString *error) const
{
    const QString path = sessionFilePath();
    if (!QFileInfo::exists(path)) {
        setError(error, {});
        return true;
    }
    if (!QFile::remove(path)) {
        setError(error, QStringLiteral("Could not remove the saved session file %1.").arg(path));
        return false;
    }
    setError(error, {});
    return true;
}

} // namespace baander::desktop
