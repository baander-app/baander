#pragma once

#include "core/playback_queue.h"

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QTimer>

#include <functional>
#include <optional>

namespace baander::playback {

/**
 * Keeps an account's music queue and player settings on this device, in one private file per
 * account. The queue comes back at the track it was at, without playing.
 */
class MusicQueueStore : public QObject
{
    Q_OBJECT

public:
    explicit MusicQueueStore(QObject *parent = nullptr);
    ~MusicQueueStore() override;

    /** For tests; the default is a directory of the application's data location. */
    void setDirectory(const QString &directory) { directory_ = directory; }
    void setQueue(core::PlaybackQueue *queue);
    /** What to store beside the queue. */
    void setSettings(std::function<QJsonObject()> settings) { settings_ = std::move(settings); }

    /**
     * Writes the previous account's state and reads the new one's. Returns the stored settings and
     * replaces the queue, with an empty one when nothing is stored. An empty account stores nothing.
     */
    QJsonObject open(const QString &account);
    QString account() const { return account_; }
    void saveLater();
    void flush();

    /** Keeps storing the queue as it is now, while another device's queue is shown. */
    void hold();
    /** Follows the queue again: the shown one from now on, or the held one put back. */
    void release(bool keepShown);

private:
    QString filePath() const;
    QJsonObject shownQueue() const;
    void restore(const QJsonObject &stored);

    QString directory_;
    QString account_;
    QPointer<core::PlaybackQueue> queue_;
    std::function<QJsonObject()> settings_;
    QTimer timer_;
    std::optional<QJsonObject> held_;
};

} // namespace baander::playback
