#include "baander/client/playback/music_queue_store.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"

#include <string_view>
#include <utility>

namespace baander::client {

namespace {

/** Collects the changes of one action into one write. */
constexpr milliseconds kSaveDelay{250};

std::string entryOf(std::string_view account)
{
    return "music-queues/" + hexEncode(sha256(account)) + ".json";
}

} // namespace

MusicQueueStore::MusicQueueStore(Loop &loop, Storage &storage, Log &log)
    : storage_(storage), log_(log), timer_(loop, [this] { flush(); })
{
}

MusicQueueStore::~MusicQueueStore()
{
    if (timer_.isActive()) flush();
}

void MusicQueueStore::setQueue(PlaybackQueue *queue)
{
    queue_ = queue;
    queueChanged_ = {};
    if (queue == nullptr) return;
    queueChanged_ = queue->changed.connect([this](const QueueChange &change) {
        if (change.tracks || change.current) saveLater();
    });
}

Json MusicQueueStore::open(std::string account)
{
    if (timer_.isActive()) flush();
    held_.reset();
    account_ = std::move(account);
    if (queue_ == nullptr) return {};
    Json stored;
    if (!account_.empty()) {
        const auto bytes = storage_.read(entryOf(account_));
        if (!bytes) log_.warning("The music queue could not be read: " + bytes.error());
        else if (*bytes) stored = Json::parse(**bytes).value_or(Json());
    }
    restore(stored);
    timer_.stop();
    return stored;
}

void MusicQueueStore::restore(const Json &stored)
{
    queue_->restore(stored["source"]["id"].string(), stored["source"]["title"].string(), stored["queue"].items(),
                    static_cast<int>(stored["currentIndex"].integer()));
}

Json MusicQueueStore::shownQueue() const
{
    const QueueState &state = queue_->state();
    return Json::object({
        {"queue", state.tracks},
        {"currentIndex", state.currentIndex},
        {"source", Json::object({{"id", state.sourceId}, {"title", state.sourceTitle}})},
    });
}

void MusicQueueStore::hold()
{
    if (queue_ != nullptr && !held_) held_ = shownQueue();
}

void MusicQueueStore::release(bool keepShown)
{
    if (!held_) return;
    const Json held = *std::exchange(held_, std::nullopt);
    if (!keepShown && queue_ != nullptr) restore(held);
    saveLater();
}

void MusicQueueStore::saveLater()
{
    if (!account_.empty()) timer_.start(kSaveDelay);
}

void MusicQueueStore::flush()
{
    timer_.stop();
    if (account_.empty() || queue_ == nullptr) return;
    Json stored = held_ ? *held_ : shownQueue();
    const Json settings = settings_ ? settings_() : Json();
    for (const auto &[name, value] : settings.members()) stored.set(name, value);
    if (const auto written = storage_.write(entryOf(account_), stored.dump()); !written) {
        log_.warning("The music queue could not be saved: " + written.error());
    }
}

} // namespace baander::client
