#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/playback/video_playback.h"

#include <optional>
#include <string>

namespace baander::client {

/**
 * What a player shows about the movie or the episode it plays, besides the picture. It is read once for each title,
 * and a title that cannot be read has none of it: the film plays without.
 */
class ShownTitle
{
public:
    explicit ShownTitle(Loop &loop) : loop_(loop) {}

    /** Reads the title with the client of whoever watches it. Without a client, and for a video of any other kind, there is nothing to show. */
    void show(ApiClient *api, const std::string &kind, const std::string &id);

    /** Empty until it is read. */
    const std::string &name() const { return name_; }
    /** The series, the season and the number of an episode, or the year, the length and the rating of a movie. */
    const std::string &line() const { return line_; }
    /** The episode before or after the shown one, from where the person left it. Nothing where there is none, or none with a video. */
    std::optional<VideoRequest> previous() const { return videoOfEpisode(previous_); }
    std::optional<VideoRequest> next() const { return videoOfEpisode(next_); }
    /** Until the title and the episodes beside it have been read, or cannot be. */
    bool isReading() const { return isReading_; }

    Signal<> changed;

private:
    static std::optional<VideoRequest> videoOfEpisode(const Json &episode);
    void readBeside(ApiClient &api, const Json &episode);

    Loop &loop_;
    const ApiClient *api_ = nullptr;
    std::string kind_;
    std::string id_;
    std::string name_;
    std::string line_;
    /** Described episodes, or null. */
    Json previous_;
    Json next_;
    bool isReading_ = false;
    /** For the title or for the episodes beside it. */
    Connection request_;
};

} // namespace baander::client
