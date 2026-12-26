#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <optional>

namespace baander::client {

/**
 * The most that a telephone or a tablet streams over a metered connection. It belongs to the device and not to
 * the account, so it is kept here.
 */
class QualityLimit
{
public:
    struct Choice
    {
        bool on = true;
        /** The lines of a picture. */
        int video = 720;
        /** The kilobits of a song in a second. */
        int music = 160;

        friend bool operator==(const Choice &, const Choice &) = default;
    };

    QualityLimit(Storage &storage, Log &log);

    const Choice &chosen() const { return chosen_; }
    /** Takes `on`, `video` and `music`, each of which may be missing. False, and nothing changes, for a value that is no choice. */
    bool choose(const Json &given);
    /** The use of the connection costs something, or no longer does. */
    void setMetered(bool metered);

    /** What holds now; nothing while no limit does. */
    std::optional<int> video() const { return holds() ? std::optional(chosen_.video) : std::nullopt; }
    std::optional<int> music() const { return holds() ? std::optional(chosen_.music) : std::nullopt; }

    /** The choice, or what holds now. */
    Signal<> changed;

private:
    bool holds() const { return metered_ && chosen_.on; }

    Storage &storage_;
    Log &log_;
    Choice chosen_;
    bool metered_ = false;
};

/** The choice, with `videoChoices` and `musicChoices`, each with `value` and `label`. */
Json toJson(const QualityLimit &limit);

} // namespace baander::client
