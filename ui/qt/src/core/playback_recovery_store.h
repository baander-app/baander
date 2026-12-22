#pragma once

#include <QJsonObject>
#include <QLockFile>
#include <QString>

#include <optional>

namespace baander::core {

/**
 * What this installation needs to release its own playback after a crash: per account, the
 * incarnation it last registered, the credential that proves it, and the last checkpoint.
 *
 * The installation is one "tab" to the server. Only the first running instance is that tab; a
 * second one gets an identity for its lifetime and keeps no records, because a registration under
 * the shared identity would end the first one's playback.
 */
class PlaybackRecoveryStore
{
public:
    PlaybackRecoveryStore(const QString &directory, const QString &deviceId);

    QString tabId() const { return tabId_; }
    bool isPersistent() const { return persistent_; }

    std::optional<QJsonObject> load(const QString &account) const;
    void save(const QString &account, const QJsonObject &record) const;
    /** Forgets an incarnation's record; a later registration's record stays. */
    void remove(const QString &account, const QString &incarnationId) const;

private:
    QString path(const QString &account) const;

    QString directory_;
    QLockFile lock_;
    QString tabId_;
    bool persistent_ = false;
};

} // namespace baander::core
