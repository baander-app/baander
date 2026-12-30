#pragma once

#include "platform/media_player.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/now_playing.h"

#include <QTemporaryDir>

namespace baander::app {

class AppController;

/** The client core's NowPlaying for the operating system, with the picture in a file that its panels can show. */
class NowPlaying : public platform::MediaPlayer
{
    Q_OBJECT

public:
    explicit NowPlaying(AppController *controller, QObject *parent = nullptr);

    const platform::MediaState &state() const override { return state_; }
    double position() const override { return playing_.controlsPosition(); }

    void play() override { playing_.play(); }
    void pause() override { playing_.pause(); }
    void togglePause() override { playing_.togglePause(); }
    void next() override { playing_.next(); }
    void previous() override { playing_.previous(); }
    void seek(double seconds) override { playing_.seekControls(seconds); }
    void seekBy(double seconds) override { playing_.seekBy(seconds); }
    void setVolume(double volume) override { playing_.setVolume(volume); }
    void setRate(double rate) override { playing_.spoken().setRate(rate); }

private:
    void refresh();
    void readArtwork(const QString &source);
    void storeArtwork(const QString &source, const QByteArray &bytes);

    AppController *controller_;
    client::NowPlaying &playing_;
    platform::MediaState state_;

    QTemporaryDir artworkDirectory_;
    int artworkCount_ = 0;
    QString artwork_;
    /** The file of the last picture, which a panel can still show while the next one is read. */
    QString shownFile_;
    QString artworkSource_;
    client::Scope scope_;
};

} // namespace baander::app
