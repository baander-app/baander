#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"

#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

/** Something the listener asked of playback on this device. */
struct PlaybackIntent
{
    enum class Action { Load, Play, Pause, TogglePause, Next, Previous, Seek, Volume, Queue, Rate };

    Action action = Action::Play;
    /** Load: what to play, in the playback protocol's form (`kind`, `publicId`, `viewing`). */
    Json media;
    /** The listener's music queue. It is empty when the intent is about a video. */
    Json::Array tracks;
    /**
     * The current track of `tracks`. For Next and Previous it is the track to go to under this
     * device's shuffle and repeat, or -1 where the queue ends.
     */
    int index = 0;
    /** Load and Seek: seconds; Volume: 0 to 1; Rate of a book or an episode: 0.5 to 3 in steps of 0.05. */
    double value = 0;
    /** Load of a book or an episode: how fast it plays. */
    std::optional<double> rate{};
    /** Load: it is only opened, and plays when somebody asks for that. */
    bool paused = false;
    /** Load: keep a paused session paused, as when the current track leaves the queue. */
    bool keepState = false;
    /** Load: music of the listener's that comes back, which starts nothing new beside a party. */
    bool comesBack = false;
    /** Load: the book or the episode that is open already goes on, maybe at another place in it. */
    bool goesOn = false;
    /** Load: what to call a video. */
    std::string title;
    /** Load of something only this device can play, such as a radio station: starts it here. */
    std::function<void()> start;
};

/** Whom playback on this device answers to: its own listener, another device or a party. */
enum class PlaybackOwner { Local, Remote, Party };

/** `local`, `remote` or `party`. */
std::string_view playbackOwnerName(PlaybackOwner owner);

/**
 * Decides who the players of this device answer to. Without another owner the listener does: the
 * players carry out what they are asked. While another device plays the account's session, or a party
 * leads playback, that owner receives every intent instead, and the players carry out only what it
 * leaves to them.
 *
 * A party outranks a remote destination, and a destination that is still held takes over again when
 * the party ends.
 */
class PlaybackAuthority
{
public:
    /** Whether the owner dealt with the intent; one it leaves goes to the next owner, then to the players. */
    using Handler = std::function<bool(const PlaybackIntent &)>;

    /** While one exists, the players obey their caller: an owner carries out a command on them. */
    class Driver
    {
    public:
        explicit Driver(const PlaybackAuthority &authority) : drivers_(authority.drivers_) { ++*drivers_; }
        ~Driver() { --*drivers_; }
        Driver(const Driver &) = delete;
        Driver &operator=(const Driver &) = delete;

    private:
        std::shared_ptr<int> drivers_;
    };

    PlaybackOwner owner() const;
    /** Takes playback for `Remote` or `Party`; a second call replaces that owner's handler. */
    void take(PlaybackOwner owner, Handler handler);
    void release(PlaybackOwner owner) { take(owner, {}); }
    /** Lets `handler` see each intent before the owner does, without owning playback; {} ends that. */
    void watch(Handler handler) { watcher_ = std::move(handler); }

    /** Whether an intent would reach anybody. A caller need not build one that does not. */
    bool isHeard() const { return *drivers_ == 0 && (watcher_ || party_ || remote_); }
    /** Hands the intent on. False means the players carry it out themselves. */
    bool offer(const PlaybackIntent &intent) const;

    /**
     * The players call this before they do or offer what the listener asks: another title, play, a pause or another
     * place. A step under a Driver is nobody's wish.
     */
    void steer() const { if (*drivers_ == 0) steered(); }

    /**
     * Whether the listener may skip and seek in what plays. Only a party withholds it, from a member
     * its host has not given control.
     */
    bool hasControl() const { return partyControl_ || owner() != PlaybackOwner::Party; }
    void setPartyControl(bool granted);

    Signal<> ownerChanged;
    /** What the listener chose before and what still waits for an answer has lost its meaning. */
    mutable Signal<> steered;
    Signal<> partyControlChanged;

private:
    Handler watcher_;
    Handler remote_;
    Handler party_;
    std::shared_ptr<int> drivers_ = std::make_shared<int>(0);
    bool partyControl_ = true;
};

} // namespace baander::client
