#include "baander/client/library/last_searches.h"

#include <algorithm>
#include <cstddef>

namespace baander::client {

namespace {

constexpr std::size_t kKept = 10;

} // namespace

const std::vector<std::string> &LastSearches::words()
{
    if (const auto kept = entry_.another()) {
        words_.clear();
        for (const Json &one : kept->items()) {
            if (!one.string().empty() && words_.size() < kKept) words_.push_back(one.string());
        }
    }
    return words_;
}

void LastSearches::remember(const std::string &searched)
{
    if (searched.empty() || (!words().empty() && words_.front() == searched)) return;
    std::erase(words_, searched);
    words_.insert(words_.begin(), searched);
    words_.resize(std::min(words_.size(), kKept));
    store();
}

void LastSearches::forget()
{
    if (words().empty()) return;
    words_.clear();
    store();
}

void LastSearches::store()
{
    Json kept = Json::array();
    for (const std::string &one : words_) kept.append(one);
    entry_.keep(kept);
    changed();
}

} // namespace baander::client
