#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/app_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/auth/device_flow.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/member_store.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/url.h"
#include "baander/client/members/active_member.h"
#include "baander/client/members/member_live_sessions.h"
#include "baander/client/members/member_manager.h"
#include "baander/client/members/member_picker.h"
#include "baander/client/members/pin_service.h"
#include "baander/client/members/pin_store.h"
#include "baander/client/platform/pin_hasher.h"

#include <functional>
#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/**
 * The client of a device that several people share, such as a television. Its members sign in by approving
 * a code on another device and take turns at it.
 *
 * It has the same names for the server's data as the client of one person, and they belong to the member
 * who uses the device. While nobody does, each of them fails with `no_active_member`. When the turn of a
 * member ends, their calls and watches fail with `member_changed`, so nothing of theirs comes after that. A
 * watch does not go over to the next member by itself, because its parameters name what the earlier one had.
 *
 * Nobody uses the device at first. `server.set` with `address` is the one name for the server, `live.pause`,
 * `live.resume` and `live.picture` hold for whoever has their turn, and addMemberNames() has the others.
 *
 * An app with a player plays for the member who uses the device, and every member can send playback to it. There
 * is one player, so its states belong to the device and stay through a switch, which empties them: `playback`,
 * `playback.position`, `queue` and `video`. So do the names of addHouseholdPlaybackNames(), which are about
 * sends and about watching together. What starts, steers and ends playback belongs to the member as their data
 * does, so that no call of theirs reaches what the next one plays. Moving playback to another device and
 * following a party need an account that is at home on the device, so their names do not exist here.
 *
 * With a player, `live.pause` ends what plays and answers when the server knows of every member that the device
 * is gone. The app waits for that before it ends or sleeps. With `standby` nobody uses the device afterwards, except the
 * only member when they have no PIN.
 */
class HouseholdClient final : public AppClient
{
public:
    /** The members have no PIN without a hasher, which has to outlive the client. */
    HouseholdClient(const ClientServices &services, PinHasher *pinHasher, Registry &names);
    ~HouseholdClient() override;

private:
    class Turn;
    struct Playback;

    void addDataNames(const ClientServices &services, Registry &names);
    void setServer(const Url &server);
    /** Keeps to the member who uses the device and to the session they have. */
    void followMember();
    void endTurn();
    /** In `standby` the device is switched off, and whoever switches it on may be somebody else. */
    void pause(bool standby, std::function<void()> done);
    /** Not for the only member, unless they have a PIN. */
    bool asksWhoIsNext() const;
    void resume();

    Loop &loop_;
    Storage &storage_;
    Log &log_;
    KeyStorage keys_;
    StoredServerAddress server_;
    MemberStore members_;
    PinStore pins_;
    /** Of the device's own sign-ins. The members have clients of their own. */
    ApiClient signIns_;
    DeviceFlow flow_;
    PinService pinService_;
    MemberLiveSessions sessions_;
    ActiveMember active_;
    MemberPicker picker_;
    MemberManager manager_;
    /** Null in an app that plays nothing. */
    const std::unique_ptr<Playback> playback_;
    Signal<> serverChanged_;
    /** Null while nobody uses the device. */
    std::shared_ptr<Turn> turn_;
    /** They go in the loop's next run. */
    std::vector<std::shared_ptr<Turn>> ended_;
    bool paused_ = false;
    Scope scope_;
};

} // namespace baander::client
