#pragma once

#include "baander/client/playback/video_playback.h"

#include "media/api_fixture.h"
#include "support/fake_player.h"

#include <algorithm>
#include <chrono>
#include <deque>
#include <map>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** What the server does for videos: it delivers, signs, moves sessions and hands out subtitles. */
struct VideoServerFixture : ApiFixture
{
    VideoServerFixture()
    {
        // The tests that wait for hours are about other things than a refresh.
        Tokens tokens = api.tokens();
        tokens.expiresAt = clock.loop.wallNow() + std::chrono::hours(24);
        api.setTokens(tokens);
    }

    /** Answers every request but those the test holds back, and runs what waits, until nothing does. */
    void run()
    {
        clock.settle();
        for (bool answered = true; answered;) {
            answered = false;
            for (std::size_t index = 0; index < http.count(); ++index) {
                if (!http.at(index).isOpen() || !answer(index)) continue;
                answered = true;
                clock.settle();
            }
        }
    }

    void advance(milliseconds duration)
    {
        for (milliseconds passed{0}; passed < duration; passed += milliseconds(100)) {
            clock.advance(milliseconds(100));
            run();
        }
    }

    int asked(std::string_view path) const
    {
        int count = 0;
        for (std::size_t index = 0; index < http.count(); ++index) count += target(index) == path;
        return count;
    }

    static std::string subtitleKey(char digit) { return "x" + std::string(32, digit); }

    /** The kind of each delivery: `original`, `cached`, `copy`, `encoded` or `incompatible`. */
    std::string kind = "original";
    /** The server encodes videos. One that does not still copies them. */
    bool encodes = true;
    /** The members that a delivery has besides. */
    Json delivery = Json::object();
    std::string missingQuality;
    std::string missingReason = "requested_quality_unavailable";
    std::optional<std::pair<int, Json>> refusedDelivery;
    /** For how long an address is signed. */
    seconds signedFor{3600};
    /** Nothing reaches the server. */
    bool down = false;
    /** The server does not answer deliveries, or those for signed streams. */
    bool holdsDeliveries = false;
    bool holdsSigns = false;
    /** The stage of encodes that are not ready, empty when they are. */
    std::string stage;
    /** How long an encoded stream begins before the position it was made for. */
    double leadIn = 0;
    /** Why the encoded sessions have ended. */
    std::string endedSessions;
    /** The subtitle files by key: the format and the bytes. */
    std::map<std::string, std::pair<std::string, std::string>> subtitles;
    std::string subtitleRevision = "rev-1";
    /** A worker is still reading the film for its subtitle files. */
    bool preparesSubtitles = false;

    std::vector<Json> deliveries;
    /** The requests that opened a session, and those that asked for one again. */
    std::vector<Json> signs;
    std::vector<Json> refreshes;
    std::vector<Json> controls;
    std::vector<std::string> releases;
    std::vector<Json> reports;
    std::vector<std::string> reportedVideos;

    /** The answers by path, for what a test needs besides. */
    std::map<std::string, Json> data;

protected:
    virtual bool answer(std::size_t index)
    {
        FakeHttp::Exchange &exchange = http.at(index);
        const std::string path = target(index);
        const Json body = exchange.json();
        if (down) return exchange.fail(HttpError::Unreachable), true;
        if (path == "/live") return exchange.answer(200, Json::object({{"draining", false}})), true;
        if (path == "/api/stream/delivery") return !holdsDeliveries && (deliver(exchange, body), true);
        if (path == "/api/stream/sign") return !holdsSigns && (sign(exchange, body), true);
        if (path.starts_with("/api/transcode/sessions/")) return control(exchange, path, body), true;
        if (path.contains("/subtitle-assets/")) return subtitle(exchange, path), true;
        if (path.starts_with("/api/activity/videos/") && path.ends_with("/progress")) {
            reports.push_back(body);
            reportedVideos.push_back(path.substr(21, path.size() - 21 - 9));
            return exchange.answer(200, Json::object({{"data", Json::object()}})), true;
        }
        if (const auto found = data.find(path); found != data.end()) return exchange.answer(200, Json::object({{"data", found->second}})), true;
        return exchange.answer(404), true;
    }

private:
    void deliver(FakeHttp::Exchange &exchange, const Json &body)
    {
        deliveries.push_back(body);
        if (refusedDelivery) return exchange.answer(refusedDelivery->first, refusedDelivery->second);
        Json answer = delivery;
        const std::string quality = body["qualityTier"].string();
        const bool missing = !missingQuality.empty() && quality == missingQuality;
        answer.set("requestId", body["requestId"]);
        if (body["sourcePlaybackFailed"].boolean()) {
            return exchange.answer(200, answer.set("kind", encodes ? "encoded" : "incompatible").set("reason", "browser_rejected_source"));
        }
        answer.set("kind", missing ? "incompatible" : kind);
        if (missing) answer.set("reason", missingReason);
        if (!missing && (kind == "original" || kind == "cached")) {
            const auto expires = std::chrono::duration_cast<seconds>((clock.loop.wallNow() + signedFor).time_since_epoch()).count();
            answer.set("url", "https://media.baander.app/video?exp=" + std::to_string(expires) + "&n=" + std::to_string(deliveries.size()));
        }
        if (!missing && kind == "copy") beginCopy(answer, body["audioStreamIndex"].integer(1));
        exchange.answer(200, answer);
    }

    /** A copy begins with the delivery, at the start of the video. The one that a request has already is named again. */
    void beginCopy(Json &answer, std::int64_t audio)
    {
        if (copy != audio) {
            copy = audio;
            ++copies;
            copyPaused = false;
            cursor = 0;
        }
        answer.set("url", "/api/transcode/video-1/master.m3u8");
        answer.set("jobId", "job-copy-" + std::to_string(copies));
        answer.set("sessionId", "session-copy-" + std::to_string(copies));
        answer.set("selection", Json::object({{"container", "mp4"}, {"transport", "hls"}, {"videoStreamIndex", 0}, {"audioStreamIndex", audio}}));
    }

    void sign(FakeHttp::Exchange &exchange, const Json &body)
    {
        const bool isRefresh = body["refresh"].boolean();
        (isRefresh ? refreshes : signs).push_back(body);
        if (isRefresh && !endedSessions.empty()) {
            return exchange.answer(410, Json::object({{"error", "The playback sessions have ended."}, {"reason", endedSessions}}));
        }
        const bool isCopy = isRefresh && body["jobIds"].items().front().string().starts_with("job-copy-");
        if (isCopy && !copy) return exchange.answer(410, Json::object({{"error", "The playback sessions have ended."}, {"reason", "cancelled"}}));
        if (!isRefresh && !encodes) return exchange.answer(403, refusal("This server does not encode videos."));
        if (!isRefresh) cursor = body["position"].number();
        const std::string session = isCopy ? "copy-" + std::to_string(copies) : std::to_string(signs.size());
        Json answer = Json::object({{"sessionId", "session-" + session}, {"jobIds", Json::Array{"job-" + session}},
                                    {"status", isCopy && copyPaused ? "paused" : "running"}});
        if (stage.empty()) {
            answer.set("ready", true);
            answer.set("url", "https://cdn.baander.app/master.m3u8?set=" + session + "." + std::to_string(cursors) + "&exp=4102444800");
            answer.set("renditionSet", session + "." + std::to_string(cursors));
            answer.set("startTime", std::max(0.0, cursor - leadIn));
            answer.set("duration", 3600);
        } else {
            answer.set("ready", false);
            answer.set("preparationStage", stage);
        }
        exchange.answer(200, answer);
    }

    void control(FakeHttp::Exchange &exchange, const std::string &path, const Json &body)
    {
        if (exchange.request.method == "DELETE") {
            releases.push_back(path.substr(path.rfind('/') + 1));
            // All sessions of a request end together.
            copy.reset();
            return exchange.answer(200, Json::object());
        }
        controls.push_back(body);
        if (body["action"].string() == "seek") {
            cursor = body["position"].number();
            ++cursors;
        } else {
            copyPaused = body["action"].string() == "pause";
        }
        exchange.answer(200, Json::object({{"data", Json::object({{"status", "running"}, {"position", cursor}})}}));
    }

    void subtitle(FakeHttp::Exchange &exchange, const std::string &path)
    {
        const std::string rest = path.substr(path.find("/subtitle-assets/") + 17);
        const std::string key = rest.substr(0, rest.find_first_of("/?"));
        const auto found = subtitles.find(key);
        if (found == subtitles.end()) return exchange.answer(404, refusal("The subtitle is unavailable."));
        const auto &[format, bytes] = found->second;
        if (!rest.ends_with("/sign") && preparesSubtitles) {
            return exchange.answer(503, refusal("Subtitle preparation is in progress.", Json::object({{"reason", "subtitle_preparation_pending"}})));
        }
        if (!rest.ends_with("/sign")) {
            exchange.head(200, {{"Content-Type", "text/plain"}});
            return exchange.done({.error = HttpError::None, .detail = {}, .body = bytes});
        }
        exchange.answer(200, Json::object({
            {"url", "/api/videos/video-1/subtitle-assets/" + key + "?sig=abc"}, {"revision", subtitleRevision},
            {"sourceRevision", "source-1"}, {"format", format}, {"mimeType", format == "font" ? "font/ttf" : "text/vtt"}}));
    }

    /** Where the present encoded session was last moved to, and how often. */
    double cursor = 0;
    int cursors = 1;
    /** The sound of the copy that the server has now. */
    std::optional<std::int64_t> copy;
    int copies = 0;
    bool copyPaused = false;
};

/** Video playback on a player in memory. */
struct VideoFixture : VideoServerFixture
{
    /** With `patience` the video waits for a server that has gone. */
    explicit VideoFixture(PlayerAbilities abilities = FakePlayer::allAbilities(), std::optional<milliseconds> patience = {})
    {
        player.has = abilities;
        player.streamsOf = [this](const PlayerItem &item) { return streamsOf(item); };
        video = std::make_unique<VideoPlayback>(clock.loop, player, progress, DestinationCapabilities(), patience);
        scope.connect(video->changed, [this](const VideoChange &change) { changes.push_back(change); });
        video->setAuthority(&authority);
        video->setApiClient(&api);
    }

    static VideoRequest film(double position = 0)
    {
        VideoRequest request;
        request.videoId = "video-1";
        request.title = "Arrival";
        request.titleKind = "movie";
        request.titleId = "movie-1";
        request.startPosition = position;
        return request;
    }

    static VideoRequest file()
    {
        VideoRequest request = film();
        request.localFile = "/films/Arrival.mp4";
        request.downloadId = "download-1";
        return request;
    }

    /**
     * The streams of the film's file. A stream that the server makes of it has one picture and one sound,
     * which are numbered anew with the sound first.
     */
    FakePlayer::Streams streamsOf(const PlayerItem &item) const
    {
        if (item.url.starts_with("https://") && kind != "original") return {{TrackKind::Audio, {0}}, {TrackKind::Video, {1}}};
        return {{TrackKind::Video, {0}}, {TrackKind::Audio, {1, 2}}, {TrackKind::Subtitle, {3, 4}}};
    }

    /** The member's next client, as after a new sign-in. */
    ApiClient &signInAgain()
    {
        ApiClient &next = clients.emplace_back(clock.loop, http);
        next.setServer(api.server());
        next.setKey(api.key());
        next.setTokens(api.tokens());
        return next;
    }

    void play(VideoRequest request)
    {
        video->play(std::move(request));
        run();
    }

    /** Plays a film of an hour that has reached this position. */
    void playTo(double position, VideoRequest request = film())
    {
        play(std::move(request));
        player.reportDuration(3600);
        player.playTo(position);
    }

    std::string state() const { return std::string(videoStateName(video->state())); }
    std::string waiting() const { return video->waiting() ? std::string(waitCauseName(video->waiting()->cause)) : std::string(); }
    const FakePlayer::Item &item() const { return player.items.at(0); }

    int count(bool VideoChange::*part) const { return static_cast<int>(std::ranges::count(changes, true, part)); }

    std::vector<std::string> actions() const
    {
        std::vector<std::string> found;
        for (const ProgressReport &report : reported) found.push_back(report.body["action"].string() + " " + shortNumber(report.body["positionSeconds"].number()));
        return found;
    }

    std::vector<std::string> fileActions() const
    {
        std::vector<std::string> found;
        for (const VideoChange &change : changes) {
            if (change.fileProgress) found.push_back((change.fileProgress->ended ? "end " : "at ") + shortNumber(change.fileProgress->position));
        }
        return found;
    }

    std::vector<std::string> subtitleFailures() const
    {
        std::vector<std::string> found;
        for (const VideoChange &change : changes) if (!change.subtitleFailure.empty()) found.push_back(change.subtitleFailure);
        return found;
    }

    static std::string shortNumber(double number) { return Json(number).dump(); }

    std::deque<ApiClient> clients;
    FakePlayer player{clock.loop};
    PlaybackAuthority authority;
    std::vector<ProgressReport> reported;
    ViewingProgress progress{clock.loop, [this](const ProgressReport &report, const std::function<void(bool)> &done) {
        reported.push_back(report);
        done(true);
    }};
    std::unique_ptr<VideoPlayback> video;
    std::vector<VideoChange> changes;
    Scope scope;
};

} // namespace baander::client::test
