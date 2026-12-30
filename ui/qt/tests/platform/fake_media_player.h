#pragma once

#include "platform/media_player.h"

#include <QStringList>

/** Records what is asked of it and shows the state it is given. */
class FakeMediaPlayer : public baander::platform::MediaPlayer
{
public:
    const baander::platform::MediaState &state() const override { return state_; }
    double position() const override { return position_; }

    void play() override { calls.append(QStringLiteral("play")); }
    void pause() override { calls.append(QStringLiteral("pause")); }
    void togglePause() override { calls.append(QStringLiteral("toggle")); }
    void next() override { calls.append(QStringLiteral("next")); }
    void previous() override { calls.append(QStringLiteral("previous")); }
    void seek(double seconds) override { calls.append(QStringLiteral("seek %1").arg(seconds)); }
    void seekBy(double seconds) override { calls.append(QStringLiteral("seek by %1").arg(seconds)); }
    void setVolume(double volume) override { calls.append(QStringLiteral("volume %1").arg(volume)); }
    void setRate(double rate) override { calls.append(QStringLiteral("rate %1").arg(rate)); }

    void show(const baander::platform::MediaState &state)
    {
        state_ = state;
        emit stateChanged();
    }

    void setPosition(double position) { position_ = position; }

    static baander::platform::MediaState song()
    {
        return {
            .status = baander::platform::MediaState::Status::Playing,
            .id = QStringLiteral("song-1"),
            .title = QStringLiteral("One"),
            .artist = QStringLiteral("ABBA"),
            .album = QStringLiteral("Gold"),
            .artwork = {},
            .duration = 180,
            .volume = 1,
            .canSkip = true,
            .canSeek = true,
        };
    }

    QStringList calls;

private:
    baander::platform::MediaState state_;
    double position_ = 0;
};
