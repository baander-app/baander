#pragma once

#include "playback/window_modes.h"

#include <QObject>
#include <QString>

class QQuickWindow;

namespace baander::playback {
class VideoPlaybackEngine;
}

namespace baander::app {

/**
 * The Bånder QML overlay above mpv's own fullscreen video window. On a LayerShellQt-capable
 * compositor it attaches the window as an overlay layer with an exclusive zone of -1; its
 * keyboard mode is Exclusive while browsing and None while video plays there, so mpv's window
 * takes keys and the overlay only draws. A film in the render context leaves the keys here.
 * Without LayerShellQt it still tracks the same state and window visibility so the app runs on a desktop.
 */
class PlaybackOverlay : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString keyboardMode READ keyboardModeString NOTIFY keyboardModeChanged)
    /** Video plays in mpv's own window. */
    Q_PROPERTY(bool playing READ playing WRITE setPlaying NOTIFY playingChanged)
    Q_PROPERTY(bool promptVisible READ promptVisible WRITE setPromptVisible NOTIFY promptVisibleChanged)
    Q_PROPERTY(bool hidden READ hidden WRITE setHidden NOTIFY hiddenChanged)
    Q_PROPERTY(bool layerShellAvailable READ layerShellAvailable CONSTANT)
    Q_PROPERTY(QString scope READ scope WRITE setScope NOTIFY scopeChanged)

public:
    explicit PlaybackOverlay(QObject *parent = nullptr);
    ~PlaybackOverlay() override;

    void attach(QQuickWindow *window);
    /** Follows an engine's active playback state, switching keyboard ownership with it. */
    void bindEngine(playback::VideoPlaybackEngine *engine);
    QQuickWindow *window() const { return window_; }
    static bool layerShellSupported();

    bool layerShellAvailable() const { return layerShellAvailable_; }
    playback::KeyboardMode keyboardMode() const { return keyboardMode_; }
    QString keyboardModeString() const;
    void setKeyboardMode(playback::KeyboardMode mode);
    bool playing() const { return playing_; }
    void setPlaying(bool playing);
    bool promptVisible() const { return promptVisible_; }
    void setPromptVisible(bool visible);
    bool hidden() const { return hidden_; }
    Q_INVOKABLE void setHidden(bool hidden);
    Q_INVOKABLE void toggleHidden() { setHidden(!hidden_); }
    QString scope() const { return scope_; }
    void setScope(const QString &scope);

signals:
    void keyboardModeChanged();
    void playingChanged();
    void promptVisibleChanged();
    void hiddenChanged();
    void scopeChanged();

private:
    void applyKeyboardMode();
    void applyEffectiveKeyboardMode();

    QQuickWindow *window_ = nullptr;
    bool layerShellAvailable_ = false;
    playback::KeyboardMode keyboardMode_ = playback::KeyboardMode::Exclusive;
    playback::KeyboardMode baseKeyboardMode_ = playback::KeyboardMode::Exclusive;
    bool playing_ = false;
    bool promptVisible_ = false;
    bool hidden_ = false;
    QString scope_ = QStringLiteral("baander");
};

} // namespace baander::app
