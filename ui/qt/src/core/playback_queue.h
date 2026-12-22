#pragma once

#include <QObject>
#include <QString>
#include <QVariantList>
#include <QVariantMap>

#include <optional>

namespace baander::core {

/**
 * The queue of music tracks the box plays or is about to play. A playlist, album, artist
 * or song detail fills it through startPlaylist(); the music engine takes the queue from
 * here and reports the current track and playing state back for now playing.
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

    QVariantList queue() const { return queue_; }
    int currentIndex() const { return currentIndex_; }
    QVariantMap currentTrack() const;
    QString currentTitle() const;
    QString currentSubtitle() const;
    bool hasQueue() const { return !queue_.isEmpty(); }
    bool isPlaying() const { return playing_; }
    QString sourceId() const { return sourceId_; }
    QString sourceTitle() const { return sourceTitle_; }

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
    struct Contents
    {
        QVariantList queue;
        int currentIndex = 0;
        bool playing = false;
        QString sourceId;
        QString sourceTitle;
    };

    QVariantList queue_;
    int currentIndex_ = 0;
    bool playing_ = false;
    QString sourceId_;
    QString sourceTitle_;
    /** The queue before the start whose signals are being sent. */
    std::optional<Contents> replaced_;
};

} // namespace baander::core
