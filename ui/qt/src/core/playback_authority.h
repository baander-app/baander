#pragma once

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QVariantList>

#include <functional>
#include <utility>

namespace baander::core {

/** Something the listener asked of playback on this device. */
struct PlaybackIntent
{
    enum class Action { Load, Play, Pause, TogglePause, Next, Previous, Seek, Volume, Queue };

    Action action = Action::Play;
    /** Load: what to play, in the playback protocol's form (`kind`, `publicId`, `viewing`). */
    QJsonObject media;
    /** Load of a song, Next, Previous and Queue: the queue as track maps. */
    QVariantList tracks;
    /**
     * The current track of `tracks`. For Next and Previous it is the track to go to under this
     * device's shuffle and repeat, or -1 where the queue ends.
     */
    int index = 0;
    /** Load and Seek: seconds; Volume: 0 to 1. */
    double value = 0;
    /** Load: keep a paused session paused, as when the current track leaves the queue. */
    bool keepState = false;
    /** Load: what to call a video. */
    QString title;
    /** Load of something only this device can play, such as a radio station: starts it here. */
    std::function<void()> start;
};

/**
 * Decides who the playback engines of this device answer to. Without another owner the listener
 * does: the engines carry out what they are asked. While another device plays the account's
 * session, or a party leads playback, that owner receives every intent instead, and the engines
 * carry out only what it leaves to them.
 *
 * A party outranks a remote destination, and a destination that is still held takes over again
 * when the party ends.
 */
class PlaybackAuthority : public QObject
{
    Q_OBJECT

public:
    enum class Owner { Local, Remote, Party };
    Q_ENUM(Owner)

    /** Whether the owner dealt with the intent; one it leaves goes to the next owner, then to the engines. */
    using Handler = std::function<bool(const PlaybackIntent &)>;

    /** While one exists, the engines obey their caller: an owner carries out a command on them. */
    class Driver
    {
    public:
        explicit Driver(PlaybackAuthority *authority);
        ~Driver();
        Q_DISABLE_COPY_MOVE(Driver)

    private:
        QPointer<PlaybackAuthority> authority_;
    };

    explicit PlaybackAuthority(QObject *parent = nullptr);

    Owner owner() const;
    /** Takes playback for `Remote` or `Party`; a second call replaces that owner's handler. */
    void take(Owner owner, Handler handler);
    void release(Owner owner);
    /** Lets `handler` see each intent before the owner does, without owning playback; {} ends that. */
    void watch(Handler handler) { watcher_ = std::move(handler); }
    /** Hands the intent on. False means the engines carry it out themselves. */
    bool offer(const PlaybackIntent &intent);

    /**
     * Whether the listener may skip and seek in what plays. Only a party withholds it, from a member
     * its host has not given control.
     */
    bool hasControl() const { return partyControl_ || owner() != Owner::Party; }
    void setPartyControl(bool granted);

signals:
    void ownerChanged();
    void partyControlChanged();

private:
    void set(Handler &slot, Handler handler);

    Handler watcher_;
    Handler remote_;
    Handler party_;
    int drivers_ = 0;
    bool partyControl_ = true;
};

} // namespace baander::core
