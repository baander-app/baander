#include "baander/client/members/account_reports.h"

#include <expected>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kEntry = "reports.json";

} // namespace

void AccountReports::open(const std::string &account, ApiClient &api, std::function<bool()> isSignedIn)
{
    account_ = account;
    queue_.emplace(api, std::move(isSignedIn));
    const auto bytes = storage_.read(kEntry);
    // What cannot be read is not replaced.
    if (!bytes) return log_.warning("The waiting reports could not be read: " + bytes.error());
    const Json stored = *bytes ? Json::parse(**bytes).value_or(Json()) : Json();
    const bool isTheirs = stored["account"].string() == account;
    if (*bytes && !isTheirs) save({});
    queue_->keep(isTheirs ? stored["reports"] : Json(), [this](const Json &waiting) { save(waiting); });
}

void AccountReports::save(const Json &waiting)
{
    std::expected<void, std::string> saved;
    if (waiting.items().empty()) saved = storage_.remove(kEntry);
    else saved = storage_.write(kEntry, Json::object({{"account", account_}, {"reports", waiting}}).dump());
    if (!saved) log_.warning("The waiting reports could not be saved: " + saved.error());
}

void AccountReports::close()
{
    queue_.reset();
    account_.clear();
}

void AccountReports::flush()
{
    if (queue_) queue_->flush();
}

void AccountReports::networkChanged()
{
    if (queue_) queue_->networkChanged();
}

void AccountReports::discard()
{
    if (queue_) queue_->discard();
    if (const auto removed = storage_.remove(kEntry); !removed) log_.warning("The waiting reports could not be removed: " + removed.error());
}

} // namespace baander::client
