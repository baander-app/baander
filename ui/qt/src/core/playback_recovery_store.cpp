#include "core/playback_recovery_store.h"

#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDebug>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QUuid>

namespace baander::core {

namespace {

QString lockPathIn(const QString &directory)
{
    QDir().mkpath(directory);
    return QDir(directory).filePath(QStringLiteral("instance.lock"));
}

} // namespace

PlaybackRecoveryStore::PlaybackRecoveryStore(const QString &directory, const QString &deviceId)
    : directory_(directory)
    , lock_(lockPathIn(directory))
{
    // The lock lives as long as its process; the age of the file says nothing.
    lock_.setStaleLockTime(0);
    persistent_ = lock_.tryLock(0);
    const QUuid tab = persistent_ ? QUuid::createUuidV5(QUuid(deviceId), QStringLiteral("playback-tab"))
                                  : QUuid::createUuid();
    tabId_ = tab.toString(QUuid::WithoutBraces);
}

QString PlaybackRecoveryStore::path(const QString &account) const
{
    const QByteArray name = QCryptographicHash::hash(account.toUtf8(), QCryptographicHash::Sha256).toHex();
    return QDir(directory_).filePath(QString::fromLatin1(name) + QStringLiteral(".json"));
}

std::optional<QJsonObject> PlaybackRecoveryStore::load(const QString &account) const
{
    if (!persistent_ || !QFileInfo::exists(path(account))) return std::nullopt;
    QString error;
    const auto content = readPrivateFile(path(account), &error);
    if (!content) {
        qWarning().noquote() << "The playback recovery record could not be read:" << error;
        return std::nullopt;
    }
    const QJsonDocument record = QJsonDocument::fromJson(*content);
    if (!record.isObject()) return std::nullopt;
    return record.object();
}

void PlaybackRecoveryStore::save(const QString &account, const QJsonObject &record) const
{
    if (!persistent_) return;
    QString error;
    if (!writePrivateFile(path(account), QJsonDocument(record).toJson(QJsonDocument::Compact), true, &error)) {
        qWarning().noquote() << "The playback recovery record could not be saved:" << error;
    }
}

void PlaybackRecoveryStore::remove(const QString &account, const QString &incarnationId) const
{
    const auto record = load(account);
    if (record && record->value(QStringLiteral("incarnationId")).toString() == incarnationId) {
        QFile::remove(path(account));
    }
}

} // namespace baander::core
