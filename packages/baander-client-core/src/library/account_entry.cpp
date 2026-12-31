#include "baander/client/library/account_entry.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"

#include <utility>

namespace baander::client {

std::string AccountEntry::name() const
{
    return folder_ + '/' + hexEncode(sha256(*owner_)) + ".json";
}

std::optional<Json> AccountEntry::another()
{
    const std::string &user = account_.account().id;
    std::string present = user.empty() ? std::string() : account_.api().server().origin() + ' ' + user;
    if (owner_ == present) return std::nullopt;
    owner_ = std::move(present);
    if (owner_->empty()) return Json();
    const auto stored = storage_.read(name());
    if (!stored) {
        log_.warning(what_ + " could not be read: " + stored.error());
        return Json();
    }
    return *stored ? Json::parse(**stored).value_or(Json()) : Json();
}

void AccountEntry::keep(const Json &value)
{
    if (!owner_ || owner_->empty()) return;
    if (const auto written = storage_.write(name(), value.dump()); !written) log_.warning(what_ + " could not be saved: " + written.error());
}

} // namespace baander::client
