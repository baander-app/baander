#include "baander/client/party/party_countdown.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/party/standing.h"

#include <algorithm>
#include <chrono>
#include <utility>

namespace baander::client {

std::int64_t secondsUntil(WallTime time, WallTime now)
{
    return std::max<std::int64_t>(0, std::chrono::ceil<seconds>(time - now).count());
}

std::string spokenSecondsText(std::int64_t seconds)
{
    return countText(seconds, "second", "seconds");
}

PartyCountdown::PartyCountdown(Loop &loop, Parties &parties, std::string party)
    : loop_(loop)
    , parties_(parties)
    , party_(std::move(party))
    , tick_(loop, [this] { look(); })
{
    scope_.connect(parties_.changed, [this] { look(); });
    look();
}

void PartyCountdown::look()
{
    const Json &party = parties_.state(party_);
    Json state;
    const auto end = partyCountdownEnd(party);
    if (end) {
        const WallTime now = parties_.serverNow().value_or(loop_.wallNow());
        const std::int64_t left = secondsUntil(*end, now);
        state = Json::object({{"title", nextPartyItem(party)["title"].string()}, {"seconds", left}, {"text", "Starts in " + spokenSecondsText(left)}});
        // The next whole second begins when one less is left.
        if (left > 0) tick_.start(*end - now - seconds(left - 1));
    }
    if (!end || state["seconds"].integer() == 0) tick_.stop();
    if (state == state_) return;
    state_ = std::move(state);
    changed();
}

} // namespace baander::client
