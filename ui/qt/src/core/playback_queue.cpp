#include "core/playback_queue.h"

#include "core/bridge/convert.h"

namespace baander::core {

PlaybackQueue::PlaybackQueue(QObject *parent)
    : QObject(parent)
{
    scope_.connect(queue_.changed, [this](const client::QueueChange &change) {
        if (change.tracks) {
            tracks_ = tracksToQt(queue_.state().tracks);
            emit queueChanged();
        }
        if (change.current) emit currentIndexChanged();
        if (change.playing) emit playingChanged();
    });
    scope_.connect(queue_.started, [this] { emit playlistStarted(sourceId(), sourceTitle(), tracks_); });
    scope_.connect(queue_.startKept, [this] { emit nowPlayingRequested(); });
}

QVariantMap PlaybackQueue::currentTrack() const
{
    return tracks_.value(currentIndex()).toMap();
}

QString PlaybackQueue::currentTitle() const
{
    return currentTrack().value(QStringLiteral("title")).toString();
}

QString PlaybackQueue::currentSubtitle() const
{
    return currentTrack().value(QStringLiteral("subtitle")).toString();
}

QString PlaybackQueue::sourceId() const
{
    return toQt(queue_.state().sourceId);
}

QString PlaybackQueue::sourceTitle() const
{
    return toQt(queue_.state().sourceTitle);
}

bool PlaybackQueue::startPlaylist(const QString &playlistId, const QString &name,
                                  const QVariantList &tracks, int startIndex)
{
    return queue_.start(toCore(playlistId), toCore(name), tracksToCore(tracks), startIndex);
}

void PlaybackQueue::undoStart()
{
    queue_.undoStart();
}

void PlaybackQueue::restore(const QString &sourceId, const QString &sourceTitle, const QVariantList &tracks,
                            int currentIndex)
{
    queue_.restore(toCore(sourceId), toCore(sourceTitle), tracksToCore(tracks), currentIndex);
}

bool PlaybackQueue::replaceQueue(const QVariantList &tracks, int currentIndex)
{
    return queue_.replace(tracksToCore(tracks), currentIndex);
}

void PlaybackQueue::playAt(int index)
{
    queue_.playAt(index);
}

void PlaybackQueue::next()
{
    queue_.next();
}

void PlaybackQueue::previous()
{
    queue_.previous();
}

void PlaybackQueue::togglePlaying()
{
    queue_.togglePlaying();
}

void PlaybackQueue::clear()
{
    queue_.clear();
}

} // namespace baander::core
