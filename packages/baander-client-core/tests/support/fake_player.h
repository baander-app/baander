#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/platform/player.h"

#include <algorithm>
#include <deque>
#include <functional>
#include <map>
#include <optional>
#include <set>
#include <stdexcept>
#include <utility>
#include <vector>

namespace baander::client::test {

/**
 * Plays nothing, but keeps its items as a player does. What a command causes is reported in the next
 * turn of the loop; time passes and items end when the test says so.
 */
class FakePlayer final : public Player
{
public:
    using Streams = std::map<TrackKind, std::vector<int>>;

    /** An item that was opened, and what the commands made of it. */
    struct Item
    {
        PlayerItem opened;
        bool paused = false;
        double position = 0;
        double level = 1;
        std::vector<SoundStage> sound;
        double audioDelay = 0;
        bool started = false;
        /** The streams that were chosen; no value for no subtitles. */
        std::map<TrackKind, std::optional<int>> tracks;
        std::optional<SubtitleFile> subtitleFile;
        /** False again once a stream or no subtitle was chosen after the file. */
        bool showsSubtitleFile = false;
        double subtitleDelay = 0;
        std::optional<Streams> streams;
    };

    enum class Opening { Works, Fails, NeverAnswers };

    struct Buffer
    {
        std::shared_ptr<HttpSink> sink;
        std::optional<bool> whole;
        bool dropped = false;
    };

    explicit FakePlayer(Loop &loop) : loop_(loop) {}

    void setHandlers(PlayerHandlers handlers) override { handlers_ = std::move(handlers); }
    PlayerAbilities abilities() const override { return has; }

    std::expected<void, std::string> prepare() override
    {
        if (broken) return std::unexpected(*broken);
        return {};
    }

    std::expected<void, std::string> open(const PlayerItem &item, bool paused) override
    {
        if (broken) return std::unexpected(*broken);
        opens.push_back(item);
        beside.reset();
        items = {newItem(item)};
        items.front().paused = paused;
        begin(item.id);
        return {};
    }

    bool append(const PlayerItem &item) override
    {
        require(has.followingItems);
        if (items.empty()) return false;
        items.push_back(newItem(item));
        items.back().paused = items.front().paused;
        return true;
    }

    void dropFollowing() override
    {
        require(has.followingItems);
        if (!items.empty()) items.resize(1);
    }

    bool openBeside(const PlayerItem &item) override
    {
        require(has.secondItem);
        if (items.empty()) return false;
        beside = newItem(item);
        begin(item.id);
        return true;
    }

    void close(ItemId id) override
    {
        if (beside && beside->opened.id == id) beside.reset();
        else if (id == currentId()) items = beside ? std::deque{*std::exchange(beside, std::nullopt)} : std::deque<Item>();
    }

    void setPaused(ItemId id, bool paused) override
    {
        if (Item *item = find(id)) item->paused = paused;
    }

    void seek(ItemId id, double seconds) override
    {
        Item *item = find(id);
        if (item == nullptr || !takesCommands(*item)) return;
        seeks.push_back(seconds);
        item->position = seconds;
        later([this, id] { handlers_.settled(id); });
    }

    double position(ItemId id) const override
    {
        const Item *item = const_cast<FakePlayer *>(this)->find(id);
        return item == nullptr ? 0 : item->position;
    }

    void setLevel(ItemId id, double level) override
    {
        if (Item *item = find(id)) item->level = level;
    }

    void setSound(ItemId id, const std::vector<SoundStage> &sound) override
    {
        require(has.processing);
        if (Item *item = find(id)) item->sound = sound;
    }

    void setAudioDelay(ItemId id, double seconds) override
    {
        require(has.audioDelay);
        if (Item *item = find(id)) item->audioDelay = seconds;
    }

    bool selectTrack(ItemId id, const TrackChoice &choice) override
    {
        const auto [kind, stream] = std::pair(choice.kind, choice.stream);
        require(kind == TrackKind::Subtitle ? has.subtitles : has.trackSelection);
        Item *item = find(id);
        if (item == nullptr || !knowsTracks || !takesCommands(*item)) return false;
        choices.push_back(choice);
        if (stream && (unclear.contains(*stream) || (item->streams && !std::ranges::contains((*item->streams)[kind], *stream)))) return false;
        item->tracks[kind] = stream;
        if (kind == TrackKind::Subtitle) item->showsSubtitleFile = false;
        return true;
    }

    bool showSubtitleFile(ItemId id, const SubtitleFile &file) override
    {
        require(has.subtitles);
        Item *item = find(id);
        if (item == nullptr || !readsSubtitles) return false;
        item->subtitleFile = file;
        item->showsSubtitleFile = true;
        // The file is a track like the others.
        later([this, id] {
            if (find(id) != nullptr && handlers_.contentsChanged) handlers_.contentsChanged(id, contents);
        });
        return true;
    }

    void hideSubtitleFile(ItemId id) override
    {
        require(has.subtitles);
        Item *item = find(id);
        if (item == nullptr) return;
        item->subtitleFile.reset();
        item->showsSubtitleFile = false;
    }

    void setSubtitleDelay(ItemId id, double seconds) override
    {
        require(has.subtitles);
        if (Item *item = find(id)) item->subtitleDelay = seconds;
    }

    bool isExact(ItemId id) const override { return exact && exclusive && id == currentId() && volume == 1 && !muted; }

    void setVolume(double to) override { volume = to; }
    void setMuted(bool to) override { muted = to; }
    void setSpeed(double to) override { speed = to; }

    void setExclusive(bool to) override
    {
        require(has.exclusiveOutput);
        exclusive = to;
    }

    void setOutput(const std::string &name) override
    {
        require(has.outputs);
        output = name;
    }

    void followOutputs() override
    {
        require(has.outputs);
        later([this] { handlers_.outputsChanged(outputs); });
    }

    std::shared_ptr<HttpSink> fillBuffer(BufferId id) override
    {
        return buffers[id].sink = std::make_shared<HttpSink>();
    }

    void endBuffer(BufferId id, bool whole) override { buffers[id].whole = whole; }
    void dropBuffer(BufferId id) override { buffers[id].dropped = true; }

    // What happens in the player without a command.

    ItemId currentId() const { return items.empty() ? 0 : items.front().opened.id; }
    const PlayerItem &current() const { return items.at(0).opened; }

    /** The current item plays up to here. */
    void playTo(double seconds)
    {
        items.at(0).position = seconds;
        handlers_.position(currentId(), seconds);
    }

    /** The current item opens at last, after Opening::NeverAnswers. */
    void openNow() { start(currentId()); }

    void reportDuration(double seconds) { handlers_.duration(currentId(), seconds); }

    /** The current item ends, and the one behind it starts. */
    void end(PlayerEnd reason = PlayerEnd::Finished)
    {
        const ItemId ended = currentId();
        if (reason == PlayerEnd::Finished && current().staysAtEnd) return handlers_.ended(ended, reason);
        items.pop_front();
        handlers_.ended(ended, reason);
        if (!items.empty() && !items.front().started) start(currentId());
    }

    /** An event of any item, for one that comes late. */
    PlayerHandlers &handlers() { return handlers_; }

    static PlayerAbilities allAbilities()
    {
        return {.followingItems = true, .gapless = true, .secondItem = true, .processing = true,
                .exclusiveOutput = true, .audioDelay = true, .outputs = true, .analysis = true, .trackSelection = true, .subtitles = true,
                .styledSubtitles = true};
    }

    PlayerAbilities has = allAbilities();
    /** open() fails for this reason. */
    std::optional<std::string> broken;
    Opening opening = Opening::Works;
    /** It cannot open what has an address that begins so. */
    std::string unreadable;
    bool exact = true;
    /** selectTrack() and showSubtitleFile() work. */
    bool knowsTracks = true;
    bool readsSubtitles = true;
    /**
     * Makes this a player that reads the media itself, as mpv does: it knows the streams of an item by what
     * this says, refuses all others, and takes no seek and no choice of a track before the item has started.
     */
    std::function<Streams(const PlayerItem &)> streamsOf;
    /** The streams of a file that this player cannot tell from others. */
    std::set<int> unclear;
    /** What it reports after a subtitle file was added. */
    ItemContents contents;

    /** The current item and those that follow it. */
    std::deque<Item> items;
    std::optional<Item> beside;
    std::map<BufferId, Buffer> buffers;
    double volume = 1;
    bool muted = false;
    double speed = 1;
    bool exclusive = false;
    std::string output;
    std::vector<AudioOutput> outputs;

    /** Everything open() was called with. */
    std::vector<PlayerItem> opens;
    std::vector<double> seeks;
    /** Every choice of a stream that came once the item knew its streams. */
    std::vector<TrackChoice> choices;

private:
    Item newItem(const PlayerItem &item) const
    {
        Item made;
        made.opened = item;
        made.position = item.start;
        made.level = item.level;
        made.sound = item.sound;
        if (streamsOf) made.streams = streamsOf(item);
        return made;
    }

    static bool takesCommands(const Item &item) { return item.started || !item.streams; }

    static void require(bool ability)
    {
        if (!ability) throw std::logic_error("The core used an ability that the player does not have.");
    }

    Item *find(ItemId id)
    {
        if (beside && beside->opened.id == id) return &*beside;
        const auto found = std::ranges::find(items, id, [](const Item &item) { return item.opened.id; });
        return found == items.end() ? nullptr : &*found;
    }

    void begin(ItemId id)
    {
        later([this, id] {
            const Item *item = find(id);
            if (item == nullptr) return;
            if (opening == Opening::Fails || (!unreadable.empty() && item->opened.url.starts_with(unreadable))) end(id);
            else if (opening == Opening::Works) start(id);
        });
    }

    void start(ItemId id)
    {
        find(id)->started = true;
        handlers_.started(id);
        if (find(id) != nullptr) handlers_.settled(id);
    }

    void end(ItemId id)
    {
        if (id == currentId()) return end(PlayerEnd::Failed);
        beside.reset();
        handlers_.ended(id, PlayerEnd::Failed);
    }

    template<class Function>
    void later(Function function)
    {
        scope_.post(loop_, std::move(function));
    }

    Loop &loop_;
    PlayerHandlers handlers_;
    Scope scope_;
};

} // namespace baander::client::test
