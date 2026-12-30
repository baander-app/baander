#pragma once

#include <QObject>
#include <QString>

namespace baander::platform {

/** What the operating system shows of playback, and which of its controls work. */
struct MediaState
{
    enum class Status { Stopped, Paused, Playing };

    Status status = Status::Stopped;
    /** Changes with what plays; empty while there is nothing to play. */
    QString id;
    QString title;
    QString artist;
    QString album;
    /** A PNG file on this device; empty without a picture and until it has arrived. */
    QString artwork;
    /** Seconds; 0 for a live stream. */
    double duration = 0;
    /** 0 to 1. */
    double volume = 1;
    /** How fast it plays, and between what it can be set; 1 for all but books and episodes. */
    double rate = 1;
    /** Seconds of the item in a second of time now: `rate`, or 0 while it stands still, also before the server has prepared it. */
    double pace = 0;
    double slowest = 1;
    double fastest = 1;
    /** How far a skip goes, in seconds. */
    double skipBack = 10;
    double skipForward = 10;
    bool canSkip = false;
    bool canSeek = false;

    bool operator==(const MediaState &) const = default;
};

/**
 * The playback that the system's media panel, the tray and the menus show and control. A request
 * that `state()` does not allow does nothing.
 */
class MediaPlayer : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    virtual const MediaState &state() const = 0;
    /** Seconds from the start. */
    virtual double position() const = 0;

    virtual void play() = 0;
    virtual void pause() = 0;
    virtual void togglePause() = 0;
    virtual void next() = 0;
    virtual void previous() = 0;
    virtual void seek(double seconds) = 0;
    /** Also past the ends of a chapter that the system shows by itself. */
    virtual void seekBy(double seconds) = 0;
    virtual void setVolume(double volume) = 0;
    virtual void setRate(double rate) = 0;

signals:
    void stateChanged();
    /** The position is not where playing on from the last known one leads, as after a seek or a stall. */
    void positionJumped();
};

} // namespace baander::platform
