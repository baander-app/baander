#include "core/playback_queue.h"

#include <algorithm>
#include <utility>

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
                                  const QVariantList &tracks, int startIndex)
{
    if (tracks.isEmpty()) return false;
    replaced_ = Contents{queue_, currentIndex_, playing_, sourceId_, sourceTitle_};
    sourceId_ = playlistId;
    sourceTitle_ = name;
    queue_ = tracks;
    currentIndex_ = qBound(0, startIndex, static_cast<int>(tracks.size()) - 1);
    playing_ = true;
    emit queueChanged();
    emit currentIndexChanged();
    emit playingChanged();
    emit playlistStarted(playlistId, name, tracks);
    if (!replaced_) return true;
    replaced_.reset();
    emit nowPlayingRequested();
    return true;
}

void PlaybackQueue::undoStart()
{
    if (!replaced_) return;
    const Contents before = *std::exchange(replaced_, std::nullopt);
    restore(before.sourceId, before.sourceTitle, before.queue, before.currentIndex);
    if (before.playing) togglePlaying();
}

void PlaybackQueue::restore(const QString &sourceId, const QString &sourceTitle, const QVariantList &tracks,
                            int currentIndex)
{
    sourceId_ = sourceId;
    sourceTitle_ = sourceTitle;
    queue_ = tracks;
    currentIndex_ = qBound(0, currentIndex, std::max(0, static_cast<int>(tracks.size()) - 1));
    const bool wasPlaying = std::exchange(playing_, false);
    emit queueChanged();
    emit currentIndexChanged();
    if (wasPlaying) emit playingChanged();
}

bool PlaybackQueue::replaceQueue(const QVariantList &tracks, int currentIndex)
{
    if (currentIndex < 0) return false;
    if (tracks.isEmpty() ? currentIndex != 0 : currentIndex >= tracks.size()) return false;
    const bool queueDifferent = queue_ != tracks;
    const QVariantMap previousTrack = currentTrack();
    const int previousIndex = currentIndex_;
    queue_ = tracks;
    currentIndex_ = currentIndex;
    if (tracks.isEmpty()) {
        sourceId_.clear();
        sourceTitle_.clear();
    }
    if (queueDifferent) emit queueChanged();
    if (previousIndex != currentIndex || currentTrack() != previousTrack) emit currentIndexChanged();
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
