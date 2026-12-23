#include "baander/client/party/party_view.h"

#include "baander/client/base/url.h"
#include "baander/client/party/reasons.h"
#include "baander/client/party/standing.h"

#include <utility>

namespace baander::client {

PartyView::PartyView(Loop &loop, ApiClient &api, LiveUpdates &live, Parties &parties, std::string party)
    : parties_(parties)
    , party_(std::move(party))
    , read_(loop, api, live)
{
    scope_.connect(read_.changed, [this] { answered(); });
    scope_.connect(parties_.changed, [this] { look(); });
    scope_.connect(parties_.touched, [this] {
        if (!followed_) read_.expire();
    });
    look();
}

Json PartyView::state() const
{
    Json party = parties_.state(party_);
    Json state = toJson(read_.state());
    if (party.isNull()) {
        if (const auto reason = failure()) state.set("failure", toJson(*reason));
        return state;
    }
    describeParty(party, parties_.account());
    state.set("loading", false).set("failure", {}).set("value", std::move(party));
    return followed_ ? state.set("outdated", false) : state;
}

std::optional<Failure> PartyView::failure() const
{
    if (!parties_.state(party_).isNull()) return std::nullopt;
    std::optional<Failure> failure = read_.state().failure;
    if (failure) explainPartyFailure(*failure);
    return failure;
}

void PartyView::tell(WatchCommand command)
{
    switch (command) {
    case WatchCommand::Show:
    case WatchCommand::Hide:
        shown_ = command == WatchCommand::Show;
        return look();
    case WatchCommand::Hold: return read_.setHeld(true);
    case WatchCommand::Release: return read_.setHeld(false);
    case WatchCommand::Refresh: return opened_ ? read_.refresh() : open();
    case WatchCommand::Retry: return opened_ ? read_.retry() : open();
    case WatchCommand::More:
    case WatchCommand::PlayerClosed: return;
    }
}

void PartyView::look()
{
    auto tell = scope_.callback([this] { changed(); });
    // What the live connection said last may be old once it no longer says anything.
    const bool lost = std::exchange(followed_, parties_.isFollowed(party_)) && !followed_;
    read_.setShown(shown_ && !followed_);
    if (!followed_ && !opened_) open();
    else if (lost) read_.expire();
    tell();
}

void PartyView::open()
{
    opened_ = true;
    read_.open({.path = "/api/party/sessions/" + percentEncoded(party_), .sampleEvery = kPartyRefresh, .failure = kPartyFailure});
}

void PartyView::answered()
{
    auto tell = scope_.callback([this] { changed(); });
    const ResourceState &answer = read_.state();
    if (answer.failure && (answer.failure->status == 403 || answer.failure->status == 404)) {
        parties_.forget(party_);
    } else if (!answer.loading && answer.value != answer_) {
        answer_ = answer.value;
        parties_.take(answer_);
    }
    tell();
}

} // namespace baander::client
