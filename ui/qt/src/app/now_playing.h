#pragma once

#include "platform/media_player.h"

#include <QElapsedTimer>
#include <QTemporaryDir>
#include <QTimer>

namespace baander::core {
class ApiClient;
}

namespace baander::app {

class AppController;

/**
 * What the now-playing bar shows and controls, for the operating system: another device while it
 * holds the account's playback, then the video in the player, then music and radio. Requests go
 * through the engines, which hand them to a remote destination or a party.
 */
class NowPlaying : public platform::MediaPlayer
{
    Q_OBJECT

public:
    explicit NowPlaying(AppController *controller, QObject *parent = nullptr);

    const platform::MediaState &state() const override { return state_; }
    double position() const override;

    void play() override;
    void pause() override;
    void togglePause() override;
    void next() override;
    void previous() override;
    void seek(double seconds) override;
    void setVolume(double volume) override;

private:
    /** The player on this device shows a video, and nothing plays on another device. */
    bool showsVideo() const;
    platform::MediaState read() const;
    void refresh();
    void followPosition();
    /** Where the picture of what plays is; empty until that is known, and without one. */
    QString artworkSource();
    core::ApiClient *artworkApi() const;
    void readArtwork(const QString &source);
    void storeArtwork(const QByteArray &bytes);

    AppController *controller_;
    platform::MediaState state_;
    /** Engines report one change through several signals; this gathers them. */
    QTimer refreshTimer_;

    double lastPosition_ = 0;
    QElapsedTimer sinceLastPosition_;

    QTemporaryDir artworkDirectory_;
    int artworkCount_ = 0;
    QString artwork_;
    QString artworkSource_;
    /** The local video whose poster or still has been asked for, and the answer. */
    QString artworkVideoId_;
    QString videoArtworkUrl_;
};

} // namespace baander::app
