#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"

#include <deque>
#include <expected>
#include <functional>
#include <map>
#include <string>
#include <vector>

namespace baander::client {

/**
 * The changes that this client makes to one area of the server's data, playlists for example. What shows
 * the area takes no answer while a change is being saved, because the server may have given it before the
 * change, and is read again afterwards.
 */
class OwnChanges
{
public:
    /** The data of the server's answer. */
    using Report = std::function<void(std::expected<Json, Failure>)>;
    /** Puts a saved change into what is shown, in place of reading it again. It gets the data of the answer. */
    using Show = std::function<void(Resource &shown, const Json &saved)>;

    /** Both have to outlive it. */
    OwnChanges(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** For as long as the scope lives. It decides from then on when the resource is held. */
    void follow(Resource &resource, Scope &scope);

    /**
     * It is saved also when the one who asked has gone by then. `sentence` is the failure's when the server
     * gives no reason. A refusal with 404 or 409 reads again, because what is shown is not what the server has.
     * Changes with the same path go one after the other: the server works on several requests at a time, and of two
     * that arrive together the first could be the one that stays.
     */
    void send(ApiRequest request, std::string sentence, Report report, Show show = {});

    /** Several changes are one until the connection ends. */
    [[nodiscard]] Connection hold();

private:
    /** What the saved changes do to what is shown. */
    struct Outcome
    {
        bool reads = false;
        std::vector<std::function<void(Resource &shown)>> shows{};
    };

    void begin();
    void end();
    /** Sends the change that waits for the one with this path. */
    void sendNext(const std::string &path);

    Loop &loop_;
    ApiClient &api_;
    int running_ = 0;
    /** By path, for as long as a change with it is on its way: those behind it. */
    std::map<std::string, std::deque<std::function<void()>>> waiting_;
    Outcome outcome_;
    Signal<> begun_;
    Signal<const Outcome &> ended_;
    Scope scope_;
};

} // namespace baander::client
