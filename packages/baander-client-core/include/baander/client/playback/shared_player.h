#pragma once

#include "baander/client/platform/player.h"

#include <array>
#include <cstddef>
#include <cstdint>

namespace baander::client {

/**
 * The one player of an app as the two that music and videos have. Each plays its own items with its own
 * volume, mute, speed and hold of the output, which take effect when it opens an item. The output itself is
 * chosen for the device, so it holds for both. Whoever uses them ends one before the other opens an item.
 */
class SharedPlayer
{
public:
    /** `player` outlives this object. Without one nothing can be opened. */
    explicit SharedPlayer(Player *player);
    ~SharedPlayer();
    SharedPlayer(const SharedPlayer &) = delete;
    SharedPlayer &operator=(const SharedPlayer &) = delete;

    Player &music() { return parts_[0]; }
    Player &video() { return parts_[1]; }

private:
    /** Items and buffers get numbers that say whose they are. */
    static constexpr std::uint64_t kParts = 2;

    class Part final : public Player
    {
    public:
        Part(SharedPlayer &shared, std::uint64_t number) : shared_(shared), number_(number) {}

        void setHandlers(PlayerHandlers handlers) override { handlers_ = std::move(handlers); }
        PlayerAbilities abilities() const override { return player() == nullptr ? PlayerAbilities() : player()->abilities(); }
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
        bool isExact(ItemId id) const override;
        bool selectTrack(ItemId id, TrackKind kind, std::optional<int> stream) override;
        bool showSubtitleFile(ItemId id, const SubtitleFile &file) override;
        void hideSubtitleFile(ItemId id) override;
        void setSubtitleDelay(ItemId id, double seconds) override;
        void setVolume(double volume) override;
        void setMuted(bool muted) override;
        void setSpeed(double speed) override;
        void setExclusive(bool exclusive) override;
        void setOutput(const std::string &name) override;
        void followOutputs() override;
        std::shared_ptr<HttpSink> fillBuffer(BufferId id) override;
        void endBuffer(BufferId id, bool whole) override;
        void dropBuffer(BufferId id) override;

        const PlayerHandlers &handlers() const { return handlers_; }

    private:
        struct Settings
        {
            double volume = 1;
            bool muted = false;
            double speed = 1;
            bool exclusive = false;
        };

        Player *player() const { return shared_.player_; }
        bool isActive() const { return shared_.active_ == this; }
        std::uint64_t outer(std::uint64_t id) const { return id == 0 ? 0 : id * kParts + number_; }
        PlayerItem outer(PlayerItem item) const;
        /** Gives the player what this part has set, once it is the one that plays. */
        void activate();

        SharedPlayer &shared_;
        const std::uint64_t number_;
        PlayerHandlers handlers_;
        Settings settings_;
    };

    PlayerHandlers handlers();

    Player *player_;
    std::array<Part, kParts> parts_{Part(*this, 0), Part(*this, 1)};
    const Part *active_ = nullptr;
};

} // namespace baander::client
