#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"

#include <cstdint>
#include <functional>
#include <map>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Turns the song ids of a queue that comes from another device into the tracks of PlaybackQueue.
 * Songs already seen in this device's own queues keep the tracks they had there.
 */
class SongLookup
{
public:
    explicit SongLookup(Loop &loop) : loop_(loop) {}

    /** The client has to outlive its time here. Another one means another account, whose library may differ. */
    void setApiClient(ApiClient *api);
    void remember(const Json::Array &tracks);
    /** Reads the unknown ones of these songs. `done(false)` means the server did not answer. */
    void resolve(const std::vector<std::string> &ids, std::function<void(bool ok)> done);
    /** The songs in this order; one the library no longer has is there as unavailable. */
    Json::Array tracks(const std::vector<std::string> &ids) const;
    bool isKnown(std::string_view id) const { return tracks_.contains(id); }
    /** 0 for a song that is not known. */
    double durationOf(std::string_view id) const;

private:
    void readPage(std::vector<std::string> missing, std::function<void(bool ok)> done);

    Loop &loop_;
    ApiClient *api_ = nullptr;
    std::map<std::string, Json, std::less<>> tracks_;
    /** Counts the accounts, so that an answer for an earlier one is dropped. */
    std::uint64_t generation_ = 0;
    Scope scope_;
};

} // namespace baander::client
