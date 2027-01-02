#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <cstddef>
#include <deque>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The media type of a prepared file by its name, such as `3.xhtml`, `s/1.css` or `r/12.png`. Nothing for a name that no such file has. */
std::optional<std::string> bookFileType(std::string_view name);

/**
 * The policy that every file has to be answered with. It is the second wall behind the check of the server: nothing in a book
 * runs, and nothing is fetched but its own files.
 */
inline constexpr const char *kBookFilePolicy
    = "default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin";

/**
 * The prepared files of one book. The server prepares a book when it is first opened, so the answer can take a while. The
 * address runs out after some hours, and another one is asked for by itself.
 *
 * A section can have hundreds of pictures, which an engine asks for all at once. A few of them are on their way at a time, so
 * that the next section, its styles and its fonts, and whatever else the app asks for need not wait until they have arrived.
 */
class BookFiles
{
public:
    enum class State {
        /** Nobody has asked for them. */
        Closed,
        /** The server is asked, or prepares the book. */
        Opening,
        Open,
        Failed,
    };
    using Answered = std::function<void(const ApiAnswer &answer)>;

    /** The first two have to outlive it. */
    BookFiles(Loop &loop, ApiClient &api, std::string bookId) : loop_(loop), api_(api), bookId_(std::move(bookId)) {}

    /** Asks for the address, also again after a failure. */
    void open();
    /** Asks for another address, as when the one here may have run out while the computer slept, and tells whether it is there. */
    void renew(std::function<void(bool isThere)> done);
    State state() const { return state_; }
    const std::optional<Failure> &failure() const { return failure_; }
    /** Of the text that the files have, empty before they are open. Another one means other places. */
    const std::string &revision() const { return revision_; }

    /**
     * Gets a file by its name. Its body goes into the sink, if there is one, as it arrives. An address that has run out is
     * replaced once, which nobody notices. No answer comes after the connection has ended.
     */
    [[nodiscard]] Connection fetch(const std::string &name, std::shared_ptr<HttpSink> sink, Answered answered);

    /** The state or the revision is another. */
    Signal<> changed;

private:
    struct Fetch
    {
        std::string name;
        std::shared_ptr<HttpSink> sink;
        Answered answered;
        /** Whether it was sent to another address than its first one. */
        bool isAskedAgain = false;
        /** The address that it was sent to last. */
        std::string address{};
        /** It is one of the pictures on their way. */
        bool hasPlace = false;
        Connection request{};
        bool isOver = false;
    };
    using Shared = std::shared_ptr<Fetch>;

    void ask();
    void opened(const ApiAnswer &answer);
    void send(const Shared &fetch);
    void fetched(const Shared &fetch, const ApiAnswer &answer);
    /** False for a picture that has to wait for another one to end. */
    bool takePlace(const Shared &fetch);
    void leavePlace(const Shared &fetch);

    Loop &loop_;
    ApiClient &api_;
    std::string bookId_;
    State state_ = State::Closed;
    std::optional<Failure> failure_;
    std::string address_;
    std::string revision_;
    std::optional<WallTime> expiresAt_;
    /** Those that wait for the address. */
    std::vector<Shared> waiting_;
    std::vector<std::function<void(bool isThere)>> renewals_;
    /** The pictures that wait for a place, in the order in which they were asked for. */
    std::deque<Shared> line_;
    std::size_t onTheirWay_ = 0;
    bool asking_ = false;
    Timer again_{loop_, [this] { ask(); }};
    Scope scope_;
};

} // namespace baander::client
