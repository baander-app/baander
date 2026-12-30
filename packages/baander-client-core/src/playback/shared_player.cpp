#include "baander/client/playback/shared_player.h"

#include <utility>

namespace baander::client {

namespace {

std::unexpected<std::string> noPlayer()
{
    return std::unexpected(std::string("This app plays nothing itself."));
}

} // namespace

SharedPlayer::SharedPlayer(Player *player) : player_(player)
{
    if (player_ != nullptr) player_->setHandlers(handlers());
}

SharedPlayer::~SharedPlayer()
{
    if (player_ != nullptr) player_->setHandlers({});
}

PlayerHandlers SharedPlayer::handlers()
{
    // An event of an item goes to the part that opened it, under the number it has there.
    const auto toOwner = [this](auto PlayerHandlers::*handler) {
        return [this, handler](std::uint64_t id, const auto &...values) {
            const auto &receive = parts_[id % kParts].handlers().*handler;
            if (receive) receive(id / kParts, values...);
        };
    };
    PlayerHandlers handlers;
    handlers.started = toOwner(&PlayerHandlers::started);
    handlers.settled = toOwner(&PlayerHandlers::settled);
    handlers.ended = toOwner(&PlayerHandlers::ended);
    handlers.position = toOwner(&PlayerHandlers::position);
    handlers.duration = toOwner(&PlayerHandlers::duration);
    handlers.sampleRate = toOwner(&PlayerHandlers::sampleRate);
    handlers.buffered = toOwner(&PlayerHandlers::buffered);
    handlers.contentsChanged = toOwner(&PlayerHandlers::contentsChanged);
    handlers.frameRate = toOwner(&PlayerHandlers::frameRate);
    handlers.hdrChanged = toOwner(&PlayerHandlers::hdrChanged);
    handlers.passthroughChanged = toOwner(&PlayerHandlers::passthroughChanged);
    handlers.silentChanged = toOwner(&PlayerHandlers::silentChanged);
    handlers.pauseChanged = toOwner(&PlayerHandlers::pauseChanged);
    handlers.waitingChanged = toOwner(&PlayerHandlers::waitingChanged);
    handlers.loading = toOwner(&PlayerHandlers::loading);
    handlers.bufferWanted = toOwner(&PlayerHandlers::bufferWanted);
    handlers.bufferGrew = toOwner(&PlayerHandlers::bufferGrew);
    handlers.bufferFailed = toOwner(&PlayerHandlers::bufferFailed);
    handlers.exactnessChanged = [this] {
        if (active_ != nullptr && active_->handlers().exactnessChanged) active_->handlers().exactnessChanged();
    };
    // Only music asks for the outputs.
    handlers.outputsChanged = [this](std::vector<AudioOutput> outputs) {
        if (parts_[0].handlers().outputsChanged) parts_[0].handlers().outputsChanged(std::move(outputs));
    };
    return handlers;
}

PlayerItem SharedPlayer::Part::outer(PlayerItem item) const
{
    item.id = outer(item.id);
    item.buffer = outer(item.buffer);
    return item;
}

void SharedPlayer::Part::activate()
{
    if (std::exchange(shared_.active_, this) == this) return;
    player()->setVolume(settings_.volume);
    player()->setMuted(settings_.muted);
    player()->setSpeed(settings_.speed);
    if (player()->abilities().exclusiveOutput) player()->setExclusive(settings_.exclusive);
}

std::expected<void, std::string> SharedPlayer::Part::prepare()
{
    if (player() == nullptr) return noPlayer();
    return player()->prepare();
}

std::expected<void, std::string> SharedPlayer::Part::open(const PlayerItem &item, bool paused)
{
    if (player() == nullptr) return noPlayer();
    activate();
    return player()->open(outer(item), paused);
}

bool SharedPlayer::Part::append(const PlayerItem &item)
{
    return isActive() && player()->append(outer(item));
}

void SharedPlayer::Part::dropFollowing()
{
    if (isActive()) player()->dropFollowing();
}

bool SharedPlayer::Part::openBeside(const PlayerItem &item)
{
    return isActive() && player()->openBeside(outer(item));
}

void SharedPlayer::Part::close(ItemId id)
{
    if (isActive()) player()->close(outer(id));
}

void SharedPlayer::Part::setPaused(ItemId id, bool paused)
{
    if (isActive()) player()->setPaused(outer(id), paused);
}

void SharedPlayer::Part::seek(ItemId id, double seconds)
{
    if (isActive()) player()->seek(outer(id), seconds);
}

double SharedPlayer::Part::position(ItemId id) const
{
    return isActive() ? player()->position(outer(id)) : 0;
}

void SharedPlayer::Part::setLevel(ItemId id, double level)
{
    if (isActive()) player()->setLevel(outer(id), level);
}

void SharedPlayer::Part::setSound(ItemId id, const std::vector<SoundStage> &sound)
{
    if (isActive()) player()->setSound(outer(id), sound);
}

void SharedPlayer::Part::setAudioDelay(ItemId id, double seconds)
{
    if (isActive()) player()->setAudioDelay(outer(id), seconds);
}

bool SharedPlayer::Part::isExact(ItemId id) const
{
    return isActive() && player()->isExact(outer(id));
}

bool SharedPlayer::Part::selectTrack(ItemId id, const TrackChoice &choice)
{
    return isActive() && player()->selectTrack(outer(id), choice);
}

bool SharedPlayer::Part::showSubtitleFile(ItemId id, const SubtitleFile &file)
{
    return isActive() && player()->showSubtitleFile(outer(id), file);
}

void SharedPlayer::Part::hideSubtitleFile(ItemId id)
{
    if (isActive()) player()->hideSubtitleFile(outer(id));
}

void SharedPlayer::Part::setSubtitleDelay(ItemId id, double seconds)
{
    if (isActive()) player()->setSubtitleDelay(outer(id), seconds);
}

void SharedPlayer::Part::setVolume(double volume)
{
    settings_.volume = volume;
    if (isActive()) player()->setVolume(volume);
}

void SharedPlayer::Part::setMuted(bool muted)
{
    settings_.muted = muted;
    if (isActive()) player()->setMuted(muted);
}

void SharedPlayer::Part::setSpeed(double speed)
{
    settings_.speed = speed;
    if (isActive()) player()->setSpeed(speed);
}

void SharedPlayer::Part::setExclusive(bool exclusive)
{
    settings_.exclusive = exclusive;
    if (isActive()) player()->setExclusive(exclusive);
}

void SharedPlayer::Part::setOutput(const std::string &name)
{
    if (player() != nullptr) player()->setOutput(name);
}

void SharedPlayer::Part::followOutputs()
{
    if (player() != nullptr) player()->followOutputs();
}

std::shared_ptr<HttpSink> SharedPlayer::Part::fillBuffer(BufferId id)
{
    return player() == nullptr ? nullptr : player()->fillBuffer(outer(id));
}

void SharedPlayer::Part::endBuffer(BufferId id, bool whole)
{
    if (player() != nullptr) player()->endBuffer(outer(id), whole);
}

void SharedPlayer::Part::dropBuffer(BufferId id)
{
    if (player() != nullptr) player()->dropBuffer(outer(id));
}

} // namespace baander::client
