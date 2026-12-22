#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"
#include "baander/client/playback/playback_queue.h"

#include <functional>
#include <optional>
#include <string>

namespace baander::client {

/**
 * Keeps an account's music queue and player settings on this device, in one private entry per
 * account. The queue comes back at the track it was at, without playing.
 */
class MusicQueueStore
{
public:
    MusicQueueStore(Loop &loop, Storage &storage, Log &log);
    /** Writes what is not written yet. */
    ~MusicQueueStore();

    /** The queue has to outlive its time here. */
    void setQueue(PlaybackQueue *queue);
    /** The members to store beside the queue. */
    void setSettings(std::function<Json()> settings) { settings_ = std::move(settings); }

    /**
     * Writes the previous account's state and reads the new one's. Returns the stored settings and
     * replaces the queue, with an empty one when nothing is stored. An empty account stores nothing.
     */
    Json open(std::string account);
    const std::string &account() const { return account_; }
    void saveLater();
    void flush();

    /** Keeps storing the queue as it is now, while another device's queue is shown. */
    void hold();
    /** Follows the queue again: the shown one from now on, or the held one put back. */
    void release(bool keepShown);

private:
    Json shownQueue() const;
    void restore(const Json &stored);

    Storage &storage_;
    Log &log_;
    PlaybackQueue *queue_ = nullptr;
    std::string account_;
    std::function<Json()> settings_;
    std::optional<Json> held_;
    Timer timer_;
    Connection queueChanged_;
};

} // namespace baander::client
