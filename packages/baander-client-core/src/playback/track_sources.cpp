#include "baander/client/playback/track_sources.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/media/signed_url.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

/** A signed address is asked for again when it has less than this left. */
constexpr milliseconds kExpiryMargin{60'000};
/** The current, the previous and the next two tracks. */
constexpr std::ptrdiff_t kKeptEncodes = 4;
constexpr milliseconds kSlotPatience{120'000};
constexpr seconds kDefaultRetry{5};
/** How often the server is asked whether a conversion is complete. */
constexpr seconds kConversionPoll{5};
/** The server answers for a copy when it has made it, and gives up after a minute. */
constexpr seconds kCopyTimeout{75};

TrackSources::Address refused(const Failure &failure)
{
    return std::unexpected(TrackSources::Refusal{
        .message = failure.message,
        .reason = failure.reason,
        .temporary = isTransientStatus(failure.status),
        .outage = isOutage(failure),
        // Another status is about the member or the server, and every other track gets it as well.
        .ofTrack = failure.status == 409,
    });
}

TrackSources::Address addressOf(const std::expected<Delivery, Failure> &delivery)
{
    if (!delivery) return refused(delivery.error());
    if (delivery->kind == DeliveryKind::Incompatible) {
        return std::unexpected(TrackSources::Refusal{.message = incompatibilityText(delivery->reason), .reason = delivery->reason, .ofTrack = true});
    }
    if (delivery->kind == DeliveryKind::Encoded) return std::string();
    if (delivery->url.empty()) {
        return std::unexpected(TrackSources::Refusal{.message = "The delivery answer carries no playable URL.", .reason = {}});
    }
    return delivery->url;
}

} // namespace

TrackSources::TrackSources(Loop &loop, Player &player, DestinationCapabilities capabilities)
    : loop_(loop)
    , player_(player)
    , capabilities_(std::move(capabilities))
{
}

void TrackSources::setApiClient(ApiClient *api)
{
    api_ = api;
    asking_.restart();
    answers_.clear();
    refusedFiles_.clear();
    servesLimit_ = true;
    lifted_.clear();
    dropEncodes();
}

void TrackSources::setParty(const std::string &party)
{
    if (party_ == party) return;
    party_ = party;
    // An answer and an encode for a party name it.
    answers_.clear();
    dropEncodes();
}

void TrackSources::setLimit(std::optional<int> kilobits, const std::set<BufferId> &read)
{
    limit_ = kilobits;
    servesLimit_ = true;
    lifted_.clear();
    dropEncodes(read);
    auto before = std::exchange(answers_, {});
    for (auto &[track, answer] : before) {
        if (answer.spoken) answers_.emplace(track, std::move(answer));
        else for (const Callback &done : answer.waiting) resolve(track, answer.bitrate, done);
    }
}

bool TrackSources::isAboveLimit(double bitrate) const
{
    return limit_ && (bitrate <= 0 || std::lround(bitrate / 1000) > *limit_);
}

bool TrackSources::exceedsLimit(const std::string &track) const
{
    const auto answer = answers_.find(track);
    return answer != answers_.end() && answer->second.exceeds;
}

bool TrackSources::liftLimit(const std::string &track)
{
    const auto encode = find(track);
    if (encode == encodes_.end() || !encode->failure || !encode->limited || lifted_.contains(track)) return false;
    const bool isRefusal = isRefused(track);
    // With 500 it says that this one track cannot be converted.
    if (!isRefusal && encode->failure->status != 500) return false;
    lifted_.emplace(track, isRefusal);
    drop(encode);
    answers_.erase(track);
    return true;
}

bool TrackSources::isKnown(const std::string &track, double start) const
{
    const auto answer = answers_.find(track);
    return answer != answers_.end() && answer->second.address && !(answer->second.converting && start > 0)
        && (!answer->second.expires || *answer->second.expires - loop_.wallNow() > kExpiryMargin);
}

void TrackSources::resolve(const Json &track, Callback done, double start)
{
    if (track["kind"].string() == "spoken") resolveSpoken(track["publicId"].string(), start, std::move(done));
    else resolve(track["publicId"].string(), track["bitrate"].number(), std::move(done));
}

void TrackSources::resolve(const std::string &track, double bitrate, Callback done)
{
    if (track.empty()) return done(std::unexpected(Refusal{.message = "The track has no public id.", .reason = {}}));
    if (isKnown(track)) return done(*answers_[track].address);
    if (api_ == nullptr) return done(std::unexpected(Refusal{.message = kNoClient, .reason = {}}));
    Answer &answer = answers_[track];
    if (answer.request == 0 && isAboveLimit(bitrate) && servesLimit(track)) {
        answer = {.address = std::string(), .expires = {}, .waiting = {}, .bitrate = bitrate, .again = {}, .copy = {}};
        return done(std::string());
    }
    answer.waiting.push_back(std::move(done));
    if (answer.request != 0) return;
    answer.bitrate = bitrate;
    negotiate(track, answer);
}

void TrackSources::negotiate(const std::string &track, Answer &answer)
{
    answer.request = ++lastRequest_;
    DeliveryRequest request;
    request.kind = answer.spoken ? "spoken" : "track";
    request.id = track;
    request.sourcePlaybackFailed = refusedFiles_.contains(track);
    request.party = answer.spoken ? std::string() : party_;
    negotiateDelivery(loop_, *api_, request, capabilities_,
                      asking_.callback([this, track, number = answer.request](const std::expected<Delivery, Failure> &delivery) {
        answered(track, number, delivery);
    }));
}

void TrackSources::answered(const std::string &track, std::uint64_t request, const std::expected<Delivery, Failure> &delivery)
{
    const auto found = answers_.find(track);
    if (found == answers_.end() || found->second.request != request) return;
    if (found->second.spoken) return answeredSpoken(track, found->second, delivery);
    Address address = addressOf(delivery);
    const std::vector<Callback> waiting = std::move(found->second.waiting);
    const double bitrate = found->second.bitrate;
    found->second = {};
    if (address) {
        // The server keeps its encodes with the most bits it allows, whatever the file has.
        const auto kept = keptBitrate(*address);
        bool exceeds = !address->empty() && isAboveLimit(kept ? static_cast<double>(*kept) : bitrate);
        if (exceeds && servesLimit(track)) {
            address = std::string();
            exceeds = false;
        }
        found->second = {.address = *address, .expires = signedUrlExpiry(*address), .waiting = {}, .bitrate = bitrate, .exceeds = exceeds,
                         .again = {}, .copy = {}};
        if (const auto lifted = lifted_.find(track); exceeds && lifted != lifted_.end() && lifted->second) {
            servesLimit_ = false;
            std::erase_if(answers_, [this](const auto &other) {
                return other.second.address && other.second.address->empty() && isAboveLimit(other.second.bitrate);
            });
        }
        resolved(track);
    }
    for (const Callback &done : waiting) done(address);
}

// The files of books and episodes

void TrackSources::resolveSpoken(const std::string &file, double start, Callback done)
{
    if (isKnown(file, start)) return done(*answers_[file].address);
    if (api_ == nullptr) return done(std::unexpected(Refusal{.message = kNoClient, .reason = {}}));
    // The address there is has expired, or does not play from there.
    if (const auto known = answers_.find(file); known != answers_.end() && known->second.address) answers_.erase(known);
    Answer &answer = answers_[file];
    answer.waiting.push_back(std::move(done));
    answer.start = start;
    if (std::exchange(answer.spoken, true)) return;
    negotiate(file, answer);
}

bool TrackSources::isConverting(const std::string &track) const
{
    const auto answer = answers_.find(track);
    return answer != answers_.end() && answer->second.converting;
}

void TrackSources::stopPreparing()
{
    std::erase_if(answers_, [](const auto &answer) { return answer.second.spoken && !answer.second.address; });
}

void TrackSources::answeredSpoken(const std::string &file, Answer &answer, const std::expected<Delivery, Failure> &delivery)
{
    if (!delivery || (delivery->kind != DeliveryKind::Copy && delivery->kind != DeliveryKind::Encoded)) {
        return settleSpoken(file, addressOf(delivery));
    }
    if (delivery->kind == DeliveryKind::Copy) awaitCopy(file, answer, delivery->url);
    else if (delivery->url.empty() || answer.start > 0) askLater(file, answer, kConversionPoll);
    else return settleSpoken(file, delivery->url, true);
    preparing(file);
}

/** The server begins the copy when it is asked for the first byte, and answers once the copy is complete. */
void TrackSources::awaitCopy(const std::string &file, Answer &answer, const std::string &address)
{
    ApiRequest request = getRequest(address);
    request.credentials = Credentials::None;
    request.headers = {{"Range", "bytes=0-0"}};
    request.inactivityTimeout = kCopyTimeout;
    answer.copy = api_->cancelAtEnd(api_->send(std::move(request), asking_.callback([this, file, address](const ApiAnswer &copy) {
        copyAnswered(file, address, copy);
    })));
}

void TrackSources::copyAnswered(const std::string &file, const std::string &address, const ApiAnswer &answer)
{
    if (answer.ok()) return settleSpoken(file, address);
    Answer &waiting = answers_[file];
    const Failure failure = failureOf(answer, loop_.wallNow());
    if (answer.status == 503) return askLater(file, waiting, std::max(failure.retryAfter, kDefaultRetry));
    // After a copy that failed the server gives the address of the file itself.
    if (answer.status == 0 || std::exchange(waiting.copyFailed, true)) return settleSpoken(file, refused(failure));
    negotiate(file, waiting);
}

void TrackSources::askLater(const std::string &file, Answer &answer, milliseconds delay)
{
    answer.again = std::make_unique<Timer>(loop_, [this, file] {
        if (const auto waiting = answers_.find(file); waiting != answers_.end()) negotiate(file, waiting->second);
    });
    answer.again->start(delay);
}

void TrackSources::settleSpoken(const std::string &file, const Address &address, bool converting)
{
    const auto answer = answers_.find(file);
    const std::vector<Callback> waiting = std::move(answer->second.waiting);
    if (address) {
        answer->second = {.address = *address, .expires = signedUrlExpiry(*address), .waiting = {}, .spoken = true, .converting = converting,
                          .again = {}, .copy = {}};
        resolved(file);
    } else {
        answers_.erase(answer);
    }
    for (const Callback &done : waiting) done(address);
}

bool TrackSources::forget(const std::string &track)
{
    const auto answer = answers_.extract(track);
    return !answer.empty() && answer.mapped().expires && *answer.mapped().expires <= loop_.wallNow();
}

void TrackSources::refuseFile(const std::string &track)
{
    refusedFiles_.insert(track);
}

std::vector<TrackSources::Encode>::iterator TrackSources::find(const std::string &track)
{
    return std::ranges::find(encodes_, track, &Encode::track);
}

std::vector<TrackSources::Encode>::const_iterator TrackSources::find(const std::string &track) const
{
    return std::ranges::find(encodes_, track, &Encode::track);
}

std::vector<TrackSources::Encode>::iterator TrackSources::find(BufferId id)
{
    return std::ranges::find(encodes_, id, &Encode::buffer);
}

bool TrackSources::isWhole(const std::string &track) const
{
    const auto encode = find(track);
    return encode != encodes_.end() && encode->whole;
}

const Failure *TrackSources::failure(const std::string &track) const
{
    const auto encode = find(track);
    return encode != encodes_.end() && encode->failure ? &*encode->failure : nullptr;
}

bool TrackSources::isRefused(const std::string &track) const
{
    const Failure *why = failure(track);
    return why != nullptr && (why->status == 403 || why->status == 404 || why->status == 409);
}

BufferId TrackSources::buffer(const std::string &track)
{
    if (failure(track) != nullptr) dropEncode(track);
    if (const auto encode = find(track); encode != encodes_.end()) return encode->buffer;
    encodes_.push_back({.track = track, .buffer = ++lastBuffer_, .failure = {}, .retry = {}, .request = {}});
    return lastBuffer_;
}

void TrackSources::drop(std::vector<Encode>::iterator encode)
{
    const BufferId id = encode->buffer;
    encodes_.erase(encode);
    player_.dropBuffer(id);
}

void TrackSources::dropEncode(const std::string &track)
{
    if (const auto encode = find(track); encode != encodes_.end()) drop(encode);
}

void TrackSources::dropEncodes(const std::set<BufferId> &read)
{
    std::vector<std::string> unread;
    for (const Encode &encode : encodes_) {
        if (!read.contains(encode.buffer)) unread.push_back(encode.track);
    }
    for (const std::string &track : unread) dropEncode(track);
}

void TrackSources::fill(BufferId id, const std::set<BufferId> &read)
{
    auto encode = find(id);
    if (encode == encodes_.end() || encode->wanted) return;
    encode->wanted = true;
    encode->patience = loop_.now() + kSlotPatience;
    std::rotate(encode, std::next(encode), encodes_.end());
    const auto isSpare = [&](const Encode &other) { return other.wanted && other.buffer != id && !read.contains(other.buffer); };
    while (std::ranges::count(encodes_, true, &Encode::wanted) > kKeptEncodes) {
        const auto oldest = std::ranges::find_if(encodes_, isSpare);
        if (oldest == encodes_.end()) break;
        drop(oldest);
    }
    request(id);
}

void TrackSources::request(BufferId id)
{
    const auto encode = find(id);
    if (encode == encodes_.end()) return;
    if (api_ == nullptr) return fail(*encode, {.message = kNoClient, .code = {}, .reason = {}});
    ApiRequest request = getRequest(withQuery("/api/stream/track", Json::object({
        {"id", encode->track}, {"format", "opus"}, {"bitrate", limit_ ? Json(*limit_ * 1000) : Json()},
        {"party", party_.empty() ? Json() : Json(party_)}})));
    encode->limited = limit_.has_value();
    request.headers = {{"Accept", "*/*"}};
    request.sink = player_.fillBuffer(id);
    encode->request = api_->cancelAtEnd(api_->send(std::move(request), asking_.callback([this, id](const ApiAnswer &answer) {
        arrived(id, answer);
    })));
}

void TrackSources::arrived(BufferId id, const ApiAnswer &answer)
{
    const auto encode = find(id);
    if (encode == encodes_.end() || encode->failure) return;
    if (answer.ok()) {
        encode->whole = true;
        return player_.endBuffer(id, true);
    }
    Failure failure = failureOf(answer, loop_.wallNow());
    const seconds delay = failure.retryAfter > seconds(0) ? failure.retryAfter : kDefaultRetry;
    if (answer.status != 503 || encode->patience - loop_.now() <= delay) return fail(*encode, std::move(failure));
    encode->retry = std::make_unique<Timer>(loop_, [this, id] { request(id); });
    encode->retry->start(delay);
    announceProgress(id);
}

void TrackSources::fail(Encode &encode, Failure failure)
{
    encode.failure = std::move(failure);
    encode.request = {};
    player_.endBuffer(encode.buffer, false);
}

void TrackSources::lose(BufferId id)
{
    const auto encode = find(id);
    if (encode == encodes_.end() || encode->failure) return;
    encode->whole = false;
    fail(*encode, {.message = "The track could not be stored.", .code = {}, .reason = {}});
}

void TrackSources::announceProgress(BufferId id)
{
    const auto encode = find(id);
    if (encode == encodes_.end()) return;
    // A listener may drop the encode.
    const std::string track = encode->track;
    progressed(track);
}

} // namespace baander::client
