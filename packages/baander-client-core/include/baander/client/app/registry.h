#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/platform/http.h"

#include <expected>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

/** What a screen tells a state that it watches. One that does not grow or go out of date ignores it. */
enum class WatchCommand {
    /** The screen is shown, as at the beginning. */
    Show,
    /** It is hidden, and what it watches is not read again before it is shown. */
    Hide,
    /** The person edits or the screen writes, so nothing may change under it. */
    Hold,
    Release,
    Refresh,
    /** Reads the next part of a list too. */
    More,
    /** Reads again after a failure and says so. */
    Retry,
    /**
     * The player has closed and left its position in the data. Reads again only without a live session,
     * which announces the position once the server has saved it. A read right now could miss it.
     */
    PlayerClosed,
};

/** What an operation is given. The bytes are a picture to upload for example. */
struct NamedCall
{
    Json parameters = {};
    std::string body = {};
    std::string bodyType = {};
    /** Takes the body of the reply as it arrives, for an operation whose reply has one. An app that calls the core from C++ can give it. */
    std::shared_ptr<HttpSink> sink = {};
    /** Null in a call that is no watch of a state. */
    std::shared_ptr<Signal<WatchCommand>> commands = {};
};

struct NamedReply
{
    Json value = {};
    std::string body = {};
    std::string bodyType = {};
};

using NamedOutcome = std::expected<NamedReply, Failure>;

/**
 * The operations and states of a client by name, such as `library.albums` or `session`. A screen or
 * an app in another language uses them and knows no route of the server.
 */
class Registry
{
public:
    /** May be called inside the start already, and does nothing once the connection has ended. */
    using Report = std::function<void(NamedOutcome)>;
    /** The connection it returns ends what it has started. */
    using Start = std::function<Connection(const NamedCall &, Report)>;

    /** Reports one outcome. */
    void addOperation(std::string name, Start start);
    /** Answers inside the call. */
    void addAction(std::string name, std::function<NamedOutcome(const NamedCall &)> action);
    /** Reports what there is to know at once, if anything, and again with every change. */
    void addState(std::string name, Start follow);
    /**
     * Reports the value at once. When one of the signals has come, the loop looks at it again in its next
     * run and reports a value that is another one, so a change that several signals tell of is one report.
     */
    template<class... Signals>
    void addState(std::string name, Loop &loop, std::function<Json()> value, Signals &...changes)
    {
        addState(std::move(name), loop, [value = std::move(value)](const NamedCall &) { return value; }, changes...);
    }
    /** The same for a value that `begin` makes for one watch. What that value holds goes with the watch. */
    template<class... Signals>
    void addState(std::string name, Loop &loop, std::function<std::function<Json()>(const NamedCall &)> begin, Signals &...changes)
    {
        addState(std::move(name), [&loop, begin = std::move(begin), &changes...](const NamedCall &call, Report report) {
            auto follower = std::make_shared<Follower>(loop, begin(call), std::move(report));
            (follower->scope.connect(changes, [follower = follower.get()](const auto &...) { follower->look(); }), ...);
            follower->tell();
            return Connection([follower]() mutable { follower.reset(); });
        });
    }

    /**
     * Adds the names of another registry, whose calls and watches `start` gets. A call has no `commands`
     * then. The other registry is not used after this.
     */
    void addNamesOf(const Registry &other, std::function<Connection(const std::string &name, const NamedCall &, Report)> start);

    /** Ends the connection with the names, for something that several of them share. */
    void keep(Connection connection) { kept_.push_back(std::move(connection)); }

    /** One outcome follows, also for a name that does not exist. A state answers with its present value. */
    [[nodiscard]] Connection call(std::string_view name, const NamedCall &call, Report report) const;
    /** Every value of a state follows, until a failure, which is the last. */
    [[nodiscard]] Connection watch(std::string_view name, const NamedCall &call, Report report) const;

private:
    struct Entry
    {
        Start start;
        bool isState = false;
    };

    /** One watch of a value that signals tell of. */
    struct Follower
    {
        Follower(Loop &appLoop, std::function<Json()> read, Report receiver)
            : loop(appLoop), value(std::move(read)), report(std::move(receiver)) {}

        void look();
        void tell();

        Loop &loop;
        std::function<Json()> value;
        Report report;
        std::optional<Json> told;
        bool looking = false;
        Scope scope;
    };

    static Connection run(const Start &start, const NamedCall &call, Report report, bool once);

    std::map<std::string, Entry, std::less<>> entries_;
    std::vector<Connection> kept_;
};

} // namespace baander::client
