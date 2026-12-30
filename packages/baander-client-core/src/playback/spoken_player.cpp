#include "baander/client/playback/spoken_player.h"

#include "baander/client/api/fetch.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

/** A rescan can give a book other files, and what plays goes on with those that are known. */
constexpr milliseconds kFreshFor = std::chrono::minutes(5);

Json::Array tracksOf(const SpokenItem &item)
{
    Json::Array tracks;
    for (const SpokenItem::File &file : item.files) {
        tracks.push_back(Json::object({{"kind", "spoken"}, {"publicId", file.publicId}, {"title", item.title}, {"length", file.duration}}));
    }
    return tracks;
}

} // namespace

QueuedReport HeardItem::report(std::string_view, double seconds, WallTime at) const
{
    const SpokenItem::Place place = item->placeAt(seconds);
    return {
        .path = listenedItemPath(*item) + "/position",
        .body = Json::object({{"file", item->files[place.file].publicId}, {"offsetMs", std::llround(place.offset * 1000)}, {"observedAt", isoTime(at)}}),
        .method = "PUT",
    };
}

Json spokenMedia(std::string_view publicId)
{
    return Json::object({{"kind", "spoken"}, {"publicId", publicId}});
}

SpokenPlayer::SpokenPlayer(Loop &loop, MusicPlayback &music, const PlaybackAuthority &authority)
    : loop_(loop)
    , music_(music)
    , authority_(authority)
    , progress_(loop, [this](const QueuedReport &report, const std::function<void(bool)> &done) {
        if (reports_ != nullptr) reports_->add(report);
        done(reports_ != nullptr);
    })
{
    scope_.connect(music_.changed, [this](const MusicChange &change) { follow(change); });
    scope_.connect(progress_.reported, [this](const QueuedReport &) {
        unreported_ = false;
        reportedAt_ = loop_.wallNow();
    });
    scope_.connect(authority_.steered, [this] { dropStart(); });
}

void SpokenPlayer::setApiClient(ApiClient *api)
{
    if (std::exchange(api_, api) == api) return;
    asking_.restart();
    read_.reset();
    dropStart();
}

void SpokenPlayer::setReports(OfflineReportQueue *reports)
{
    reports_ = reports;
    if (reports != nullptr) progress_.flush();
}

void SpokenPlayer::read(const std::string &publicId, std::function<void(const std::expected<SpokenItem, Failure> &)> done)
{
    if (read_ && read_->publicId == publicId && loop_.now() - readAt_ < kFreshFor) return done(SpokenItem(*read_));
    if (api_ == nullptr) return done(refused("no_client", kNoClient));
    fetch(loop_, *api_, getRequest(spokenItemPath(publicId)), spokenItemFrom,
          asking_.callback([this, done = std::move(done)](const std::expected<SpokenItem, Failure> &item) {
              if (item) {
                  read_ = *item;
                  readAt_ = loop_.now();
              }
              done(item);
          }));
}

void SpokenPlayer::start(const std::string &publicId, double seconds, double rate, bool paused, Done done)
{
    dropStart();
    started_ = std::move(done);
    read(publicId, starting_.callback([this, seconds, rate, paused](const std::expected<SpokenItem, Failure> &item) {
        if (!item) return endStart(std::unexpected(item.error()));
        open(*item, seconds, rate, paused);
        endStart({});
    }));
}

void SpokenPlayer::dropStart()
{
    starting_.restart();
    endStart({});
}

void SpokenPlayer::endStart(const std::expected<void, Failure> &outcome)
{
    if (const Done done = std::exchange(started_, {})) done(outcome);
}

void SpokenPlayer::open(SpokenItem item, double seconds, double rate, bool paused)
{
    const bool isAnother = item_ != item;
    if (isAnother) {
        leave();
        progress_.watch({.item = item});
        reportedAt_.reset();
        ended_ = false;
        item_ = std::move(item);
    }
    seeks_ = false;
    rate_ = speechSpeed(rate);
    moveTo(seconds, paused, isAnother);
    changed();
}

void SpokenPlayer::moveTo(double seconds, bool paused, bool isAnother)
{
    const PlaybackAuthority::Driver driver(authority_);
    position_ = std::clamp(seconds, 0.0, item_->duration);
    const SpokenItem::Place place = item_->placeAt(position_);
    const MusicState state = music_.state();
    const bool holdsFile = !isAnother && music_.playsFiles() && std::cmp_equal(place.file, music_.fileIndex()) && !ended_
                           && state != MusicState::Idle && state != MusicState::Error;
    // Nothing is left to play there.
    ended_ = paused && position_ >= item_->duration;
    if (holdsFile) {
        if (paused) music_.pause();
        music_.seek(place.offset);
        if (!paused) music_.play();
    } else {
        music_.playFiles(tracksOf(*item_), static_cast<int>(place.file), place.offset, paused);
    }
    music_.setSpeed(rate_);
}

void SpokenPlayer::play()
{
    if (!item_) return;
    if (ended_) return moveTo(0, false);
    const PlaybackAuthority::Driver driver(authority_);
    music_.play();
}

void SpokenPlayer::pause()
{
    if (!item_) return;
    const PlaybackAuthority::Driver driver(authority_);
    music_.pause();
}

void SpokenPlayer::seek(double seconds)
{
    if (!item_ || !std::isfinite(seconds)) return;
    seeks_ = true;
    moveTo(seconds, state() != MusicState::Playing && state() != MusicState::Loading);
    positionChanged();
}

void SpokenPlayer::setRate(double rate)
{
    if (!item_) return;
    rate_ = speechSpeed(rate);
    music_.setSpeed(rate_);
    changed();
}

MusicState SpokenPlayer::state() const
{
    if (!item_) return MusicState::Idle;
    return ended_ ? MusicState::Paused : music_.state();
}

void SpokenPlayer::follow(const MusicChange &change)
{
    if (!item_) return;
    if (!music_.playsFiles()) {
        leave();
        item_.reset();
        progress_.watch({});
        return changed();
    }
    if (change.finished) {
        ended_ = true;
        position_ = item_->duration;
        progress_.report("end", position_, loop_.wallNow());
    } else if (change.position || change.track) {
        followPosition();
    }
    const MusicState state = this->state();
    if (change.settled && std::exchange(seeks_, false)) progress_.report("seek", position_, loop_.wallNow());
    if (change.state && state != MusicState::Playing && state != MusicState::Loading) leave();
    // A listener may destroy this.
    auto tellPosition = scope_.callback([this] { positionChanged(); });
    if (change.state || change.waiting || change.finished) changed();
    if (change.position || change.finished) tellPosition();
}

void SpokenPlayer::followPosition()
{
    const SpokenItem::File &file = item_->files[static_cast<std::size_t>(music_.fileIndex())];
    position_ = file.start + std::min(music_.position(), file.duration);
    const bool isHeard = music_.state() == MusicState::Playing && !music_.isSettling();
    if (isHeard) unreported_ = true;
    progress_.tick(position_, isHeard, loop_.wallNow());
}

void SpokenPlayer::leave()
{
    if (item_ && unreported_) progress_.report("pause", position_, loop_.wallNow());
}

} // namespace baander::client
