#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"
#include "baander/client/media/track_choice.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Reads and saves the audio and subtitle choices a member made for the series that is being watched.
 * A save names the version it replaces. When another device saved in between, the server answers 409;
 * the choice is then read again and saved over the version that was read, once.
 */
class SeriesTrackPreferences
{
public:
    using Done = std::function<void(const std::expected<void, Failure> &)>;

    SeriesTrackPreferences(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** The choices of a video that is no episode can only be read. */
    void watch(std::string videoId, std::string episodeId);
    const AudioSelection &audio() const { return audio_; }
    const SubtitleSelection &subtitle() const { return subtitle_; }

    /** Reads both choices. The failure is that of the first one that could not be read. */
    void load(Done done);
    void saveAudio(std::string_view trackKey, Done done);
    /** An empty key saves that the member wants no subtitles. */
    void saveSubtitle(std::string_view trackKey, Done done);

    bool hasPendingSaves() const { return pendingSaves_ > 0; }
    /** Calls back once no save is on its way, at once when that is so now. */
    void whenIdle(std::function<void()> callback);

private:
    template<class Selection>
    struct Resource
    {
        const char *path;
        std::optional<Selection> (*read)(const Json &);
        Selection SeriesTrackPreferences::*selection;
    };
    struct Save
    {
        std::string query;
        std::uint64_t title = 0;
        Json trackKey;
        Done done;
        bool repeated = false;
    };

    static const Resource<AudioSelection> kAudio;
    static const Resource<SubtitleSelection> kSubtitle;

    std::string query() const;
    template<class Selection>
    void read(const Resource<Selection> &resource, const std::string &query, std::uint64_t title,
              std::function<void(const std::expected<Selection, Failure> &)> done);
    template<class Selection>
    void save(const Resource<Selection> &resource, Json trackKey, Done done);
    template<class Selection>
    void put(const Resource<Selection> &resource, Save save, int version);
    void finish(const Done &done, const std::expected<void, Failure> &result);

    Loop &loop_;
    ApiClient &api_;
    std::string videoId_;
    std::string episodeId_;
    /** Counts the titles, so that a late answer does not change the choice of the next one. */
    std::uint64_t title_ = 0;
    AudioSelection audio_;
    SubtitleSelection subtitle_;
    int pendingSaves_ = 0;
    std::vector<std::function<void()>> idleWaiters_;
    Scope scope_;
};

} // namespace baander::client
