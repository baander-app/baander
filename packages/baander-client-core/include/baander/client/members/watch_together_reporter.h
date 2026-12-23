#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/members/watch_together.h"

#include <functional>
#include <string>
#include <vector>

namespace baander::client {

/**
 * Reports what a group watched for its other members. The starter's own reports are those of the playback
 * itself, and the others get the same ones, each through their own account.
 */
class WatchTogetherReporter
{
public:
    /** Posts one report with the account of this member. */
    using Sender = std::function<void(const std::string &member, const std::string &path, const Json &body)>;

    WatchTogetherReporter(const WatchTogether &group, Sender sender) : group_(group), sender_(std::move(sender)) {}

    void watch(WatchedTitle title);
    /** The members whose libraries do not hold the title, which is therefore not reported for them. */
    void setExcluded(std::vector<std::string> members) { excluded_ = std::move(members); }
    /** The members a report goes out for. */
    std::vector<std::string> recipients() const;

    /** Hands a progress report of the starter on. */
    void mirror(const ProgressReport &report);
    /** The credits of the episode began, with which it counts as watched. Only the first call after watch() reports. */
    void reportCredits(double position, WallTime at);

private:
    const WatchTogether &group_;
    Sender sender_;
    WatchedTitle title_;
    std::vector<std::string> excluded_;
    bool creditsReported_ = false;
};

} // namespace baander::client
