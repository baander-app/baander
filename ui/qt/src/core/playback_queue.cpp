#include "core/playback_queue.h"

namespace baander::core {

PlaybackQueue::PlaybackQueue(QObject *parent)
    : QObject(parent)
{
}

QVariantMap PlaybackQueue::currentTrack() const
{
    if (currentIndex_ < 0 || currentIndex_ >= queue_.size()) return {};
    return queue_.at(currentIndex_).toMap();
}

QString PlaybackQueue::currentTitle() const
{
    return currentTrack().value(QStringLiteral("title")).toString();
}

QString PlaybackQueue::currentSubtitle() const
{
    return currentTrack().value(QStringLiteral("subtitle")).toString();
}

bool PlaybackQueue::startPlaylist(const QString &playlistId, const QString &name,
                                  const QVariantList &tracks)
{
    if (tracks.isEmpty()) return false;
    sourceId_ = playlistId;
    sourceTitle_ = name;
    queue_ = tracks;
    currentIndex_ = 0;
    playing_ = true;
    emit queueChanged();
    emit currentIndexChanged();
    emit playingChanged();
    emit playlistStarted(playlistId, name, tracks);
    emit nowPlayingRequested();
    return true;
}

bool PlaybackQueue::replaceQueue(const QVariantList &tracks, int currentIndex)
{
    if (currentIndex < 0) return false;
    if (tracks.isEmpty() ? currentIndex != 0 : currentIndex >= tracks.size()) return false;
    const bool queueDifferent = queue_ != tracks;
    const bool indexDifferent = currentIndex_ != currentIndex;
    queue_ = tracks;
    currentIndex_ = currentIndex;
    if (tracks.isEmpty()) {
        sourceId_.clear();
        sourceTitle_.clear();
    }
    if (queueDifferent) emit queueChanged();
    if (indexDifferent) emit currentIndexChanged();
    return true;
}

void PlaybackQueue::playAt(int index)
{
    if (queue_.isEmpty()) return;
    const int clamped = qBound(0, index, static_cast<int>(queue_.size()) - 1);
    const bool indexChanged = clamped != currentIndex_;
    const bool playChanged = !playing_;
    currentIndex_ = clamped;
    playing_ = true;
    if (indexChanged) emit currentIndexChanged();
    if (playChanged) emit playingChanged();
}

void PlaybackQueue::next()
{
    if (queue_.isEmpty()) return;
    if (currentIndex_ + 1 >= queue_.size()) return;
    ++currentIndex_;
    emit currentIndexChanged();
}

void PlaybackQueue::previous()
{
    if (queue_.isEmpty() || currentIndex_ <= 0) return;
    --currentIndex_;
    emit currentIndexChanged();
}

void PlaybackQueue::togglePlaying()
{
    if (queue_.isEmpty()) return;
    playing_ = !playing_;
    emit playingChanged();
}

void PlaybackQueue::clear()
{
    if (queue_.isEmpty() && sourceId_.isEmpty() && !playing_) return;
    queue_.clear();
    sourceId_.clear();
    sourceTitle_.clear();
    currentIndex_ = 0;
    const bool wasPlaying = playing_;
    playing_ = false;
    emit queueChanged();
    emit currentIndexChanged();
    if (wasPlaying) emit playingChanged();
}

} // namespace baander::core
