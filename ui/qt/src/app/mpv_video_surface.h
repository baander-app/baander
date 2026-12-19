#pragma once

#include <QPointer>
#include <QQuickFramebufferObject>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::playback {
class VideoPlaybackEngine;
}

namespace baander::app {

/**
 * A Qt Quick framebuffer item that paints the libmpv render-context output into the scene
 * graph. It is used on platforms where mpv cannot own a native fullscreen video window
 * (macOS, Windows, and Linux without LayerShellQt); controls and overlay QML stay above it.
 */
class MpvVideoSurface : public QQuickFramebufferObject
{
    Q_OBJECT
    QML_ELEMENT
    Q_PROPERTY(QObject *engine READ engineObject WRITE setEngine NOTIFY engineChanged)
    Q_PROPERTY(bool active READ isActive WRITE setActive NOTIFY activeChanged)

public:
    explicit MpvVideoSurface(QQuickItem *parent = nullptr);
    ~MpvVideoSurface() override;

    QObject *engineObject() const { return engineObject_; }
    playback::VideoPlaybackEngine *engine() const;
    void setEngine(QObject *engine);

    bool isActive() const { return active_; }
    void setActive(bool active);

    Renderer *createRenderer() const override;

signals:
    void engineChanged();
    void activeChanged();

private:
    QObject *engineObject_ = nullptr;
    QPointer<playback::VideoPlaybackEngine> engine_;
    bool active_ = false;
};

} // namespace baander::app
