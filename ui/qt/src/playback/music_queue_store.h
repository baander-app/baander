#pragma once

#include "core/bridge/qt_storage.h"
#include "core/playback_queue.h"

#include "baander/client/playback/music_queue_store.h"

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QString>

#include <functional>

namespace baander::playback {

/** The client core's MusicQueueStore over 0600 files in the client's data directory. */
class MusicQueueStore : public QObject
{
    Q_OBJECT

public:
    explicit MusicQueueStore(QObject *parent = nullptr);

    /** For tests; the default is the application's data location. */
    void setDirectory(const QString &directory) { storage_ = core::QtPrivateStorage(directory); }
    void setQueue(core::PlaybackQueue *queue);
    void setSettings(std::function<QJsonObject()> settings);

    QJsonObject open(const QString &account);
    QString account() const;
    void saveLater() { store_.saveLater(); }
    void flush() { store_.flush(); }
    void hold() { store_.hold(); }
    void release(bool keepShown) { store_.release(keepShown); }

private:
    core::QtPrivateStorage storage_;
    core::QtLog log_;
    QPointer<core::PlaybackQueue> queue_;
    client::MusicQueueStore store_;
};

} // namespace baander::playback
