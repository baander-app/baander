#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <cstddef>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** A server that answered a search of the local network. Its name and version are untrusted text. */
struct AnnouncedServer
{
    std::string name;
    /** An origin that a person may be offered: `https`, or `http` on a local host. */
    std::string url;
    std::string version;
    /** Where the answer came from, as the app writes addresses. */
    std::string sender;

    bool isEncrypted() const { return url.starts_with("https:"); }

    friend bool operator==(const AnnouncedServer &, const AnnouncedServer &) = default;
};

/**
 * The servers that answer a search of the local network. The app has the sockets: while somebody looks
 * for a server, it sends the datagram `BAANDER_DISCOVER` to UDP port 41234 of the network each second and
 * hands over what comes back. Anybody on the network can answer.
 */
class ServerAnnouncements
{
public:
    static constexpr std::size_t kMaximum = 64;

    /** A server that has not answered for as long as `expiry` leaves the list. */
    explicit ServerAnnouncements(Loop &loop, milliseconds expiry = seconds(5));

    /** An answer counts when its name, url, version, api_version and timestamp are texts of at most 256 characters. */
    void receive(std::string_view datagram, std::string sender);
    void clear();

    /** In the order of their first answers, which a repeated answer keeps. */
    std::vector<AnnouncedServer> servers() const;

    /** The list shows something else. */
    Signal<> changed;

private:
    struct Entry
    {
        AnnouncedServer server;
        MonotonicTime heardAt;
    };

    void expire();

    Loop &loop_;
    milliseconds expiry_;
    std::vector<Entry> entries_;
    Timer timer_;
};

} // namespace baander::client
