#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/playback/playback_queue.h"

#include <QObject>
#include <QString>
#include <QVariantList>
#include <QVariantMap>

namespace baander::core {

/**
 * The client core's PlaybackQueue for QML and the music engine. A playlist, album, artist or song
 * detail fills it through startPlaylist().
 */
class PlaybackQueue : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QVariantList queue READ queue NOTIFY queueChanged)
    Q_PROPERTY(int currentIndex READ currentIndex NOTIFY currentIndexChanged)
    Q_PROPERTY(QVariantMap currentTrack READ currentTrack NOTIFY currentIndexChanged)
    Q_PROPERTY(QString currentTitle READ currentTitle NOTIFY currentIndexChanged)
    Q_PROPERTY(QString currentSubtitle READ currentSubtitle NOTIFY currentIndexChanged)
    Q_PROPERTY(bool hasQueue READ hasQueue NOTIFY queueChanged)
    Q_PROPERTY(bool playing READ isPlaying NOTIFY playingChanged)
    Q_PROPERTY(QString sourceId READ sourceId NOTIFY queueChanged)
    Q_PROPERTY(QString sourceTitle READ sourceTitle NOTIFY queueChanged)

public:
    explicit PlaybackQueue(QObject *parent = nullptr);

    client::PlaybackQueue &coreQueue() { return queue_; }

    QVariantList queue() const { return tracks_; }
    int currentIndex() const { return queue_.state().currentIndex; }
    QVariantMap currentTrack() const;
    QString currentTitle() const;
    QString currentSubtitle() const;
    bool hasQueue() const { return !tracks_.isEmpty(); }
    bool isPlaying() const { return queue_.state().playing; }
    QString sourceId() const;
    QString sourceTitle() const;

    Q_INVOKABLE bool startPlaylist(const QString &playlistId, const QString &name,
                                   const QVariantList &tracks, int startIndex = 0);
    /** Puts back what startPlaylist() replaced. Only a handler of its signals can still do that. */
    void undoStart();
    /** Puts a stored queue back without playing it. */
    void restore(const QString &sourceId, const QString &sourceTitle, const QVariantList &tracks,
                 int currentIndex);
    /** Replaces the queue and cursor without touching playback state or source identity. */
    bool replaceQueue(const QVariantList &tracks, int currentIndex);
    Q_INVOKABLE void playAt(int index);
    Q_INVOKABLE void next();
    Q_INVOKABLE void previous();
    Q_INVOKABLE void togglePlaying();
    Q_INVOKABLE void clear();

signals:
    void queueChanged();
    void currentIndexChanged();
    void playingChanged();
    void playlistStarted(const QString &playlistId, const QString &name, const QVariantList &tracks);
    void nowPlayingRequested();

private:
    client::PlaybackQueue queue_;
    /** The queue's tracks in Qt's types. */
    QVariantList tracks_;
    client::Scope scope_;
};

} // namespace baander::core
