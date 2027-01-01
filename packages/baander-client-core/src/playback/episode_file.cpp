#include "baander/client/playback/episode_file.h"

#include "baander/client/admin/figures.h"
#include "baander/client/api/fetch.h"
#include "baander/client/playback/spoken_item.h"

#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr seconds kBetweenLooks{1};
constexpr seconds kLongestLook{10};
constexpr int kLostAfter = 3;

constexpr auto kFailures = std::to_array<Label>({
    {"no_answer", "The publisher's server did not answer."},
    {"refused", "The publisher's server refused to send this episode."},
    {"not_found", "The publisher no longer has this episode."},
    {"not_public", "The address of this episode leads to no public server."},
    {"too_slow", "The publisher's server is too slow."},
    {"too_large", "This episode is too large for this server."},
    {"not_audio", "What the publisher sent is no audio that Bånder plays."},
    {"storage_full", "There is no room for this episode. An administrator can raise the limit for podcasts."},
});
constexpr const char *kUnknownFailure = "The server could not get this episode.";
constexpr const char *kGone = "This episode is no longer in your libraries.";

} // namespace

EpisodeFile::EpisodeFile(Loop &loop)
    : loop_(loop)
    , nextLook_(loop, [this] { ask(getRequest(path_)); })
{
}

std::optional<EpisodeFile::Seen> EpisodeFile::seenFrom(const Json &answer)
{
    const Json &data = answer["data"];
    Seen seen{.state = data["state"].string(), .percent = maybeInt(data["percent"]), .failure = data["failure"].string()};
    if (seen.state.empty()) return std::nullopt;
    return seen;
}

void EpisodeFile::get(ApiClient &api, const std::string &publicId, Report report)
{
    stop();
    api_ = &api;
    path_ = episodePath(publicId) + "/file";
    report_ = std::move(report);
    isAsked_ = false;
    unanswered_ = 0;
    ApiRequest request = getRequest(path_);
    request.method = "POST";
    ask(std::move(request));
}

void EpisodeFile::stop()
{
    scope_.restart();
    nextLook_.stop();
    report_ = {};
    api_ = nullptr;
}

void EpisodeFile::ask(ApiRequest request)
{
    request.inactivityTimeout = kLongestLook;
    fetch(loop_, *api_, std::move(request), seenFrom, scope_.callback([this](const std::expected<Seen, Failure> &seen) { received(seen); }));
}

void EpisodeFile::received(const std::expected<Seen, Failure> &seen)
{
    if (!seen) {
        const Failure &failure = seen.error();
        if (isAsked_ && mayPass(failure) && ++unanswered_ < kLostAfter) return nextLook_.start(kBetweenLooks);
        return finish(std::unexpected(failure.status == 404 ? client::failure("gone", kGone) : failure));
    }
    isAsked_ = true;
    unanswered_ = 0;
    if (seen->state == "kept") return finish(Progress{.isHere = true, .percent = 100});
    if (seen->state != "asked" && seen->state != "fetching") {
        return finish(refused(seen->failure.empty() ? "file_failed" : seen->failure, labelIn(kFailures, seen->failure, kUnknownFailure)));
    }
    nextLook_.start(kBetweenLooks);
    // The one who hears it may stop this.
    const Report report = report_;
    report(Progress{.isHere = false, .percent = seen->percent});
}

void EpisodeFile::finish(const std::expected<Progress, Failure> &outcome)
{
    const Report report = std::exchange(report_, {});
    report(outcome);
}

} // namespace baander::client
