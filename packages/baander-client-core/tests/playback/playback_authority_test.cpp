#include "baander/client/playback/playback_authority.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

using Action = PlaybackIntent::Action;

PlaybackAuthority::Handler always(bool dealsWith)
{
    return [dealsWith](const PlaybackIntent &) { return dealsWith; };
}

} // namespace

TEST_CASE("a party outranks another device, which takes over again after it")
{
    PlaybackAuthority authority;
    std::vector<std::string> owners;
    const Connection changes = authority.ownerChanged.connect([&] { owners.emplace_back(playbackOwnerName(authority.owner())); });
    CHECK(authority.owner() == PlaybackOwner::Local);
    authority.take(PlaybackOwner::Remote, always(true));
    authority.take(PlaybackOwner::Remote, always(false));
    authority.take(PlaybackOwner::Party, always(true));
    authority.release(PlaybackOwner::Party);
    authority.release(PlaybackOwner::Remote);
    authority.take(PlaybackOwner::Local, always(true));
    CHECK(owners == std::vector<std::string>{"remote", "party", "remote", "local"});
    CHECK(authority.owner() == PlaybackOwner::Local);
}

TEST_CASE("an intent goes on to whoever deals with it")
{
    PlaybackAuthority authority;
    std::vector<std::string> asked;
    const auto handler = [&asked](std::string name, Action dealsWith) {
        return [&asked, name = std::move(name), dealsWith](const PlaybackIntent &intent) {
            asked.push_back(name);
            return intent.action == dealsWith;
        };
    };
    CHECK_FALSE(authority.isHeard());
    CHECK_FALSE(authority.offer({.action = Action::Load}));
    authority.take(PlaybackOwner::Remote, handler("remote", Action::Queue));
    authority.take(PlaybackOwner::Party, handler("party", Action::Pause));
    authority.watch(handler("watcher", Action::Load));
    CHECK(authority.isHeard());
    CHECK(authority.offer({.action = Action::Load}));
    CHECK(authority.offer({.action = Action::Pause}));
    CHECK(authority.offer({.action = Action::Queue}));
    CHECK_FALSE(authority.offer({.action = Action::Seek}));
    CHECK(asked == std::vector<std::string>{"watcher", "watcher", "party", "watcher", "party", "remote", "watcher", "party", "remote"});
}

TEST_CASE("a watcher hears intents without owning playback")
{
    PlaybackAuthority authority;
    authority.watch(always(true));
    CHECK(authority.owner() == PlaybackOwner::Local);
    CHECK(authority.offer({.action = Action::Play}));
    authority.watch({});
    CHECK_FALSE(authority.offer({.action = Action::Play}));
}

TEST_CASE("nobody hears an intent while an owner drives the players")
{
    PlaybackAuthority authority;
    authority.take(PlaybackOwner::Party, always(true));
    {
        const PlaybackAuthority::Driver outer(authority);
        const PlaybackAuthority::Driver inner(authority);
        CHECK_FALSE(authority.isHeard());
        CHECK_FALSE(authority.offer({.action = Action::Play}));
    }
    CHECK(authority.offer({.action = Action::Play}));

    auto gone = std::make_unique<PlaybackAuthority>();
    const PlaybackAuthority::Driver driver(*gone);
    gone.reset();
}

TEST_CASE("a handler may release its owner")
{
    PlaybackAuthority authority;
    int asked = 0;
    authority.take(PlaybackOwner::Remote, [&asked](const PlaybackIntent &) { return ++asked > 0; });
    authority.take(PlaybackOwner::Party, [&authority, name = std::string("a party of some length")](const PlaybackIntent &) {
        authority.release(PlaybackOwner::Party);
        return name.empty();
    });
    CHECK(authority.offer({.action = Action::Pause}));
    CHECK(asked == 1);
    CHECK(authority.owner() == PlaybackOwner::Remote);
}

TEST_CASE("only a party withholds control")
{
    PlaybackAuthority authority;
    int changes = 0;
    const Connection counts = authority.partyControlChanged.connect([&changes] { ++changes; });
    authority.setPartyControl(false);
    authority.setPartyControl(false);
    CHECK(changes == 1);
    CHECK(authority.hasControl());
    authority.take(PlaybackOwner::Party, always(true));
    CHECK_FALSE(authority.hasControl());
    authority.setPartyControl(true);
    CHECK(authority.hasControl());
}
