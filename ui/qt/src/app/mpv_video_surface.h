#pragma once

#include <QPointer>
#include <QQuickFramebufferObject>
#include <QtQmlIntegration/qqmlintegration.h>

#include <memory>

namespace baander::playback {
class VideoPlaybackEngine;
}

namespace baander::app {

/**
 * Paints the picture of the engine into the scene graph while the engine uses the render context: on Linux with
 * LayerShellQt for a film inside the window, elsewhere always. QML lies above it.
 *
 * The surface owns mpv's render context. The render thread makes it once the surface is active, in a visible
 * window, and mpv runs. It goes again on that thread before the picture moves to another output, and before the
 * window is hidden.
 */
class MpvVideoSurface : public QQuickFramebufferObject
{
    Q_OBJECT
    QML_ELEMENT
    Q_PROPERTY(QObject *engine READ engineObject WRITE setEngine NOTIFY engineChanged)
    Q_PROPERTY(bool active READ isActive WRITE setActive NOTIFY activeChanged)

public:
    /** mpv's render context in one window. Only the render thread of that window touches it. */
    class RenderContext;

    explicit MpvVideoSurface(QQuickItem *parent = nullptr);
    ~MpvVideoSurface() override;

    QObject *engineObject() const { return engineObject_; }
    playback::VideoPlaybackEngine *engine() const;
    void setEngine(QObject *engine);

    bool isActive() const { return active_; }
    void setActive(bool active);

    Renderer *createRenderer() const override;
    void releaseResources() override;
    /** Makes or frees the context. The render thread calls it while the main thread waits. */
    void synchronizeContext();

signals:
    void engineChanged();
    void activeChanged();

protected:
    void itemChange(ItemChange change, const ItemChangeData &value) override;

private:
    /** Draws in this window from now on; null for none. */
    void followWindow(QQuickWindow *window);
    /** Follows whether the surface draws. */
    void updateDrawing();
    /** Takes mpv out of the context and frees it. */
    void leaveContext();
    /** Has the render thread free the context that mpv has left, and waits for it. */
    void freeContext();

    QObject *engineObject_ = nullptr;
    QPointer<playback::VideoPlaybackEngine> engine_;
    QPointer<QQuickWindow> window_;
    std::shared_ptr<RenderContext> context_;
    bool active_ = false;
    /** Active and in a visible window. */
    bool draws_ = false;
    /** The context exists, and the engine knows of it or is about to. */
    bool ready_ = false;
};

} // namespace baander::app
