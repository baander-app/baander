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

#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/** What a household's device is beside the services every client has. */
struct HouseholdDevice
{
    /** Servers list the members' sign-ins under it. */
    std::string name;
    /** Null where the platform has none: the members have no PIN then. It has to outlive the client. */
    PinHasher *pinHasher = nullptr;
};

/**
 * The client of a device that several people share, such as a television. Its members sign in by approving
 * a code on another device and take turns at it.
 *
 * It has the same names for the server's data as the client of one person, and they belong to the member
 * who uses the device. While nobody does, each of them fails with `no_active_member`. When the turn of a
 * member ends, their calls and watches fail with `member_changed`, so nothing of theirs comes after that. A
 * watch does not go over to the next member by itself, because its parameters name what the earlier one had.
 *
 * Nobody uses the device at first. `server.set` with `address` is the one name for the server, `live.pause`
 * and `live.resume` hold for whoever has their turn, and addMemberNames() has the others.
 */
class HouseholdClient final : public AppClient
{
public:
    HouseholdClient(const ClientServices &services, const HouseholdDevice &device, Registry &names);
    ~HouseholdClient() override;

private:
    class Turn;

    void addDataNames(const ClientServices &services, Registry &names);
    void setServer(const Url &server);
    /** Keeps to the member who uses the device and to the session they have. */
    void followMember();
    void endTurn();
    void setPaused(bool paused);

    Loop &loop_;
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
    Signal<> serverChanged_;
    /** Null while nobody uses the device. */
    std::shared_ptr<Turn> turn_;
    /** They go in the loop's next run. */
    std::vector<std::shared_ptr<Turn>> ended_;
    bool paused_ = false;
    Scope scope_;
};

} // namespace baander::client
