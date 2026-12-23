#include "baander/client/playback/radio_player.h"

#include "baander/client/base/url.h"
#include "baander/client/library/radio.h"

#include <algorithm>
#include <functional>
#include <utility>

namespace baander::client {

namespace {

std::vector<std::string> streamsOf(const Json &station)
{
    Json::Array streams = station["streams"].items();
    std::erase_if(streams, [](const Json &stream) { return !isWebAddress(stream["url"].string()); });
    std::ranges::stable_sort(streams, std::greater(), [](const Json &stream) { return stream["reliability"].number(); });
    std::vector<std::string> addresses;
    for (const Json &stream : streams) addresses.push_back(stream["url"].string());
    return addresses;
}

} // namespace

RadioPlayer::RadioPlayer(Loop &loop, MusicPlayback &playback) : loop_(loop), playback_(playback)
{
    scope_.connect(playback_.changed, [this](const MusicChange &change) { playbackChanged(change); });
}

void RadioPlayer::setApiClient(ApiClient *api)
{
    if (std::exchange(api_, api) != api) reported_.clear();
}

std::expected<void, std::string> RadioPlayer::play(Json station)
{
    std::vector<std::string> streams = streamsOf(station);
    if (streams.empty()) return std::unexpected(station["name"].string("The station") + " has no streams.");
    describeStation(station);
    start({.station = std::move(station), .streams = std::move(streams)});
    return {};
}

std::expected<void, std::string> RadioPlayer::toggle(Json station)
{
    const Json &present = playing_.station["publicId"];
    if (present.isNull() || present != station["publicId"] || failed_) return play(std::move(station));
    stop();
    return {};
}

void RadioPlayer::start(Choice choice)
{
    chosen_ = std::move(choice);
    const Json &station = chosen_.station;
    std::vector<std::string> others = chosen_.streams;
    std::ranges::rotate(others, others.begin() + static_cast<std::ptrdiff_t>(chosen_.stream));
    others.erase(others.begin());
    playback_.playRadio({
        .url = chosen_.streams[chosen_.stream],
        .title = station["name"].string("Radio"),
        .stationId = station["publicId"].string(),
        .artworkUrl = station["logo"].string(),
        .others = std::move(others),
    });
}

void RadioPlayer::stop()
{
    if (!playing_.station.isNull()) playback_.stop();
}

void RadioPlayer::playbackChanged(const MusicChange &change)
{
    if (!change.track && !change.state) return;
    if (change.track) {
        const auto &radio = playback_.radio();
        const auto known = radio ? std::ranges::find(playing_.streams, radio->url) : playing_.streams.end();
        if (radio && !chosen_.streams.empty() && radio->url == chosen_.streams[chosen_.stream]) {
            playing_ = chosen_;
            failed_ = false;
        } else if (known != playing_.streams.end()) {
            playing_.stream = static_cast<std::size_t>(known - playing_.streams.begin());
            failed_ = false;
        } else if (!playing_.station.isNull()) {
            // Music that starts and a stop from anywhere end the radio.
            leave();
            return changed();
        }
    }
    if (playing_.station.isNull()) return;
    // The playback is still in the middle of the failure.
    if (playback_.state() == MusicState::Error) scope_.post(loop_, [this] { streamFailed(); });
    else if (playback_.state() == MusicState::Playing) report();
    changed();
}

void RadioPlayer::streamFailed()
{
    if (playing_.station.isNull() || failed_ || playback_.state() != MusicState::Error) return;
    if (!playback_.hasGivenUp() && playing_.stream + 1 < playing_.streams.size()) {
        Choice next = playing_;
        ++next.stream;
        return start(std::move(next));
    }
    failed_ = true;
    changed();
}

void RadioPlayer::report()
{
    const std::string &stream = playing_.streams[playing_.stream];
    if (api_ == nullptr || stream == reported_) return;
    reported_ = stream;
    // Playback does not depend on the answer: a session that the server missed is corrected by the next station.
    const Json session = Json::object({{"stationId", playing_.station["publicId"]}, {"streamUrl", stream}});
    api_->send(jsonRequest("POST", "/api/radio/session/start", session), [](const ApiAnswer &) {});
}

void RadioPlayer::leave()
{
    playing_ = {};
    failed_ = false;
    if (std::exchange(reported_, {}).empty() || api_ == nullptr) return;
    api_->send(jsonRequest("POST", "/api/radio/session/stop", Json::object()), [](const ApiAnswer &) {});
}

RadioPlayer::State RadioPlayer::state() const
{
    if (playing_.station.isNull()) return State::None;
    if (failed_) return State::Failed;
    if (playback_.state() == MusicState::Playing) return State::Playing;
    return playback_.state() == MusicState::Paused ? State::Paused : State::Connecting;
}

std::string RadioPlayer::statusText() const
{
    switch (state()) {
    case State::None: return {};
    case State::Connecting: return playing_.stream == 0 ? "Connecting…" : "Trying stream " + std::to_string(playing_.stream + 1) + "…";
    case State::Playing: return "LIVE";
    case State::Paused: return "Paused";
    case State::Failed: return "Unavailable";
    }
    return {};
}

std::string_view nameOf(RadioPlayer::State state)
{
    switch (state) {
    case RadioPlayer::State::None: return "";
    case RadioPlayer::State::Connecting: return "connecting";
    case RadioPlayer::State::Playing: return "playing";
    case RadioPlayer::State::Paused: return "paused";
    case RadioPlayer::State::Failed: return "failed";
    }
    return "";
}

} // namespace baander::client
