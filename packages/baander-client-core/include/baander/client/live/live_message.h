#pragma once

#include "baander/client/base/json.h"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What the account may follow, and whether the server's publication of changes keeps up. */
struct LiveAuthority
{
    std::vector<std::string> families;
    /** Another one means that the account's rights have changed. */
    std::string fingerprint;
    bool healthy = false;
};

enum class LiveMessageType {
    /** Answers the subscription. */
    Ready,
    /** Data of the named families may have changed. */
    Changed,
    /** The account's rights have changed; the families are those it had. */
    Reset,
    /** Says at intervals that the subscription lives. */
    Health,
};

struct LiveMessage
{
    LiveMessageType type = LiveMessageType::Health;
    std::string subscriptionId;
    /** Grows with each change of the account's rights. */
    std::int64_t generation = 0;
    LiveAuthority authority;
};

/** One `live.*` message of the server; nothing for another message or one that breaks the contract. */
std::optional<LiveMessage> parseLiveMessage(const Json &message);
/** The answer of `/api/live/recovery`, which has the authority of a message without its subscription. */
std::optional<LiveAuthority> parseLiveRecovery(const Json &answer);

/** Whether the text is this many lower-case hexadecimal digits, as the server writes its ids and tickets. */
bool isHexId(std::string_view text, std::size_t digits);

} // namespace baander::client
