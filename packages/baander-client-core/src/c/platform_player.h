#pragma once

#include "c/platform_services.h"

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/platform/player.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace baander::client::c {

/** The bytes of a request go into this buffer of the app's player, or to the call for a file with this id. */
struct PlatformBuffer final : HttpSink
{
    explicit PlatformBuffer(BufferId number) : id(number) {}

    const BufferId id;
};

/** What the app reports is delivered in the loop's next run. */
class PlatformPlayer final : public Player
{
public:
    /** The platform has a player. */
    PlatformPlayer(Platform &platform, Loop &loop) : platform_(platform), loop_(loop) {}

    void setHandlers(PlayerHandlers handlers) override { handlers_ = std::move(handlers); }
    PlayerAbilities abilities() const override;

    std::expected<void, std::string> prepare() override;
    std::expected<void, std::string> open(const PlayerItem &item, bool paused) override;
    bool append(const PlayerItem &item) override;
    void dropFollowing() override;
    bool openBeside(const PlayerItem &item) override;
    void close(ItemId id) override;

    void setPaused(ItemId id, bool paused) override;
    void seek(ItemId id, double seconds) override;
    double position(ItemId id) const override;
    void setLevel(ItemId id, double level) override;
    void setSound(ItemId id, const std::vector<SoundStage> &sound) override;
    void setAudioDelay(ItemId id, double seconds) override;
    bool selectTrack(ItemId id, const TrackChoice &choice) override;
    bool showSubtitleFile(ItemId id, const SubtitleFile &file) override;
    void hideSubtitleFile(ItemId id) override;
    void setSubtitleDelay(ItemId id, double seconds) override;
    bool isExact(ItemId id) const override;

    void setVolume(double volume) override;
    void setMuted(bool muted) override;
    void setSpeed(double speed) override;
    void setExclusive(bool exclusive) override;
    void setOutput(const std::string &name) override;
    void followOutputs() override;

    std::shared_ptr<HttpSink> fillBuffer(BufferId id) override { return std::make_shared<PlatformBuffer>(id); }
    void endBuffer(BufferId id, bool whole) override;
    void dropBuffer(BufferId id) override;

    /** False for an event this interface does not have. */
    bool report(std::int32_t event, std::int64_t id, double value);
    void reportOutputs(std::vector<AudioOutput> outputs);
    void reportContents(std::int64_t id, ItemContents contents);

private:
    /** Calls a function of the app's table with its context. After the end of the client it gives a zero. */
    template<class Result, class... Parameters, class... Arguments>
    Result tell(Result (*baander_player::*function)(void *, Parameters...), Arguments... arguments) const;
    /** Calls the handler of an event in the loop's next run. */
    template<class... Parameters, class... Arguments>
    void later(std::function<void(Parameters...)> PlayerHandlers::*handler, Arguments... arguments);

    Platform &platform_;
    Loop &loop_;
    PlayerHandlers handlers_;
    Scope scope_;
};

} // namespace baander::client::c
