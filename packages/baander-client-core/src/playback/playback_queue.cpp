#include "baander/client/playback/playback_queue.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

int lastIndex(const Json::Array &tracks)
{
    return std::max(0, static_cast<int>(tracks.size()) - 1);
}

} // namespace

const Json &PlaybackQueue::currentTrack() const
{
    static const Json none;
    return state_.tracks.empty() ? none : state_.tracks[static_cast<std::size_t>(state_.currentIndex)];
}

QueueChange PlaybackQueue::put(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index, bool playing)
{
    const bool wasPlaying = state_.playing;
    const int current = std::clamp(index, 0, lastIndex(tracks));
    state_ = {
        .tracks = std::move(tracks),
        .currentIndex = current,
        .playing = playing,
        .sourceId = std::move(sourceId),
        .sourceTitle = std::move(sourceTitle),
        .shuffleOrder = {},
        .repeat = state_.repeat,
    };
    return {.tracks = true, .current = true, .playing = playing != wasPlaying};
}

bool PlaybackQueue::start(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index)
{
    if (tracks.empty()) return false;
    replaced_ = std::make_shared<QueueState>(state_);
    // It ends when a listener undoes the start, starts another queue or deletes this one.
    const std::weak_ptr<QueueState> announced = replaced_;
    changed(put(std::move(sourceId), std::move(sourceTitle), std::move(tracks), index, true));
    if (!announced.expired()) started();
    if (announced.expired()) return true;
    replaced_.reset();
    startKept();
    return true;
}

void PlaybackQueue::undoStart()
{
    if (!replaced_) return;
    const QueueState before = *std::exchange(replaced_, nullptr);
    const bool wasPlaying = std::exchange(state_, before).playing;
    changed({.tracks = true, .current = true, .playing = before.playing != wasPlaying});
}

void PlaybackQueue::restore(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index)
{
    changed(put(std::move(sourceId), std::move(sourceTitle), std::move(tracks), index, false));
}

bool PlaybackQueue::replace(Json::Array tracks, int index)
{
    if (index < 0 || index > lastIndex(tracks)) return false;
    const Json previousTrack = currentTrack();
    QueueChange change{.tracks = tracks != state_.tracks, .current = index != state_.currentIndex};
    state_.currentIndex = index;
    if (change.tracks) {
        state_.tracks = std::move(tracks);
        state_.shuffleOrder.clear();
    }
    if (state_.tracks.empty()) {
        state_.sourceId.clear();
        state_.sourceTitle.clear();
    }
    change.current = change.current || currentTrack() != previousTrack;
    if (change != QueueChange()) changed(change);
    return true;
}

void PlaybackQueue::setOrder(std::vector<int> shuffleOrder, RepeatMode repeat)
{
    if (state_.shuffleOrder == shuffleOrder && state_.repeat == repeat) return;
    state_.shuffleOrder = std::move(shuffleOrder);
    state_.repeat = repeat;
    changed({.order = true});
}

void PlaybackQueue::moveTo(int index)
{
    state_.currentIndex = index;
    changed({.current = true});
}

void PlaybackQueue::playAt(int index)
{
    if (state_.tracks.empty()) return;
    const int previous = std::exchange(state_.currentIndex, std::clamp(index, 0, lastIndex(state_.tracks)));
    const QueueChange change{.current = state_.currentIndex != previous, .playing = !std::exchange(state_.playing, true)};
    if (change != QueueChange()) changed(change);
}

void PlaybackQueue::next()
{
    if (state_.currentIndex < lastIndex(state_.tracks)) moveTo(state_.currentIndex + 1);
}

void PlaybackQueue::previous()
{
    if (state_.currentIndex > 0) moveTo(state_.currentIndex - 1);
}

void PlaybackQueue::togglePlaying()
{
    if (state_.tracks.empty()) return;
    state_.playing = !state_.playing;
    changed({.playing = true});
}

void PlaybackQueue::clear()
{
    if (state_.tracks.empty() && state_.sourceId.empty() && !state_.playing) return;
    changed(put({}, {}, {}, 0, false));
}

} // namespace baander::client
