#pragma once

#include "baander/client/base/url.h"
#include "baander/client/platform/storage.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The origin of the server whose address a person entered, or a sentence that says what is wrong with
 * it. An international host name has to be in its ASCII form: the tables for it are the app's.
 */
std::expected<Url, std::string> serverAddress(std::string_view text);

/**
 * Whether a host, as Url::host() has it, is on this device or in its own network by its text alone: a
 * loopback or private address, or an mDNS `.local` name. Another name can lead to such an address too.
 */
bool isLocalHost(std::string_view host);

/** The same for an IP address as a system writes it, an IPv6 one without brackets. */
bool isLocalAddress(std::string_view address);

/** What a person should know of a server's address before they sign in, with what it is `about`. Both are empty for nothing. */
struct AddressNotice
{
    /** `network` or `encryption`. */
    std::string about;
    std::string text;
};

/**
 * An address that is local by its own text works only in this network, where people expect no encryption. A name that
 * `leadsHere` is not proof of that: it can lead to the server from outside as well, and whoever answers for names in a
 * strange network can lead every name there.
 */
AddressNotice addressNotice(const Url &address, bool leadsHere);

/** What to tell a person who has saved this address, or none. */
std::string savedSentence(const Url &address);

/** The server this device uses, for an app without settings of its own for it. */
class StoredServerAddress
{
public:
    explicit StoredServerAddress(Storage &storage) : storage_(storage) {}

    /** Empty when there is none. A failure is the storage's reason. */
    std::expected<Url, std::string> load();
    /** Stores what a person entered; an empty text is for no server. The answer is what now holds. */
    std::expected<Url, std::string> save(std::string_view text);

private:
    Storage &storage_;
};

} // namespace baander::client
