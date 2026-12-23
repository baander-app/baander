#include "app/playback_overlay.h"

#include "core/identity.h"
#include "playback/video_playback_engine.h"

#include <QColor>
#include <QQuickWindow>

#ifdef BAANDER_QT_HAVE_LAYERSHELLQT
#include <LayerShellQt/Window>
#endif

namespace baander::app {

PlaybackOverlay::PlaybackOverlay(QObject *parent)
    : QObject(parent)
{
}

PlaybackOverlay::~PlaybackOverlay() = default;

bool PlaybackOverlay::layerShellSupported()
{
#ifdef BAANDER_QT_HAVE_LAYERSHELLQT
    return true;
#else
    return false;
#endif
}

QString PlaybackOverlay::keyboardModeString() const
{
    return playback::keyboardModeName(keyboardMode_);
}

void PlaybackOverlay::attach(QQuickWindow *window)
{
    window_ = window;
    if (window_ == nullptr) return;
    window_->setTitle(core::identity::displayName.toString());
#ifdef BAANDER_QT_HAVE_LAYERSHELLQT
    if (auto *layer = LayerShellQt::Window::get(window_)) {
        layerShellAvailable_ = true;
        layer->setLayer(LayerShellQt::Window::LayerOverlay);
        layer->setAnchors(LayerShellQt::Window::Anchors(
            LayerShellQt::Window::AnchorTop | LayerShellQt::Window::AnchorBottom
            | LayerShellQt::Window::AnchorLeft | LayerShellQt::Window::AnchorRight));
        layer->setExclusiveZone(-1);
        layer->setScope(scope_);
        layer->setWantsToBeOnActiveScreen(false);
        window_->setColor(Qt::transparent);
        applyKeyboardMode();
    }
#endif
}

void PlaybackOverlay::bindEngine(playback::VideoPlaybackEngine *engine)
{
    if (engine == nullptr) return;
    const auto apply = [this, engine] {
        const QString state = engine->state();
        const bool active = state == QStringLiteral("negotiating") || state == QStringLiteral("loading")
            || state == QStringLiteral("playing") || state == QStringLiteral("paused");
        setPlaying(active && !engine->usesRenderContext());
    };
    connect(engine, &playback::VideoPlaybackEngine::stateChanged, this, apply);
    connect(engine, &playback::VideoPlaybackEngine::renderModeChanged, this, apply);
    apply();
}

void PlaybackOverlay::setKeyboardMode(playback::KeyboardMode mode)
{
    baseKeyboardMode_ = mode;
    applyEffectiveKeyboardMode();
}

void PlaybackOverlay::setPlaying(bool playing)
{
    if (playing_ == playing) return;
    playing_ = playing;
    baseKeyboardMode_ = playback::keyboardModeForPlayback(playing);
    applyEffectiveKeyboardMode();
    emit playingChanged();
}

void PlaybackOverlay::setPromptVisible(bool visible)
{
    if (promptVisible_ == visible) return;
    promptVisible_ = visible;
    applyEffectiveKeyboardMode();
    emit promptVisibleChanged();
}

void PlaybackOverlay::applyEffectiveKeyboardMode()
{
    const playback::KeyboardMode effective = promptVisible_ ? playback::KeyboardMode::Exclusive
                                                           : baseKeyboardMode_;
    if (keyboardMode_ == effective) return;
    keyboardMode_ = effective;
    applyKeyboardMode();
    emit keyboardModeChanged();
}

void PlaybackOverlay::setHidden(bool hidden)
{
    if (hidden_ == hidden) return;
    hidden_ = hidden;
    if (window_ != nullptr) {
        if (hidden_) window_->hide();
        else window_->show();
    }
    emit hiddenChanged();
}

void PlaybackOverlay::setScope(const QString &scope)
{
    if (scope_ == scope) return;
    scope_ = scope;
#ifdef BAANDER_QT_HAVE_LAYERSHELLQT
    if (window_ != nullptr) {
        if (auto *layer = LayerShellQt::Window::get(window_)) layer->setScope(scope_);
    }
#endif
    emit scopeChanged();
}

void PlaybackOverlay::applyKeyboardMode()
{
#ifdef BAANDER_QT_HAVE_LAYERSHELLQT
    if (window_ == nullptr) return;
    auto *layer = LayerShellQt::Window::get(window_);
    if (layer == nullptr) return;
    switch (keyboardMode_) {
    case playback::KeyboardMode::Exclusive:
        layer->setKeyboardInteractivity(LayerShellQt::Window::KeyboardInteractivityExclusive);
        break;
    case playback::KeyboardMode::None:
        layer->setKeyboardInteractivity(LayerShellQt::Window::KeyboardInteractivityNone);
        break;
    case playback::KeyboardMode::OnDemand:
        layer->setKeyboardInteractivity(LayerShellQt::Window::KeyboardInteractivityOnDemand);
        break;
    }
#endif
}

} // namespace baander::app
