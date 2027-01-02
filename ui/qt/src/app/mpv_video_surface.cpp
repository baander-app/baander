#include "app/mpv_video_surface.h"

#include "playback/video_playback_engine.h"

#include <QGuiApplication>
#include <QMetaObject>
#include <QOpenGLContext>
#include <QOpenGLFramebufferObject>
#include <QQuickWindow>
#include <QRunnable>
#include <QSemaphore>

#ifdef BAANDER_QT_HAVE_MPV
#include <mpv/render.h>
#include <mpv/render_gl.h>
#endif

#include <atomic>
#include <utility>

namespace baander::app {

class MpvVideoSurface::RenderContext
{
public:
    /** True when the context exists. */
    bool create(playback::VideoPlaybackEngine *engine)
    {
        leaving_ = false;
#ifdef BAANDER_QT_HAVE_MPV
        if (exists_) return true;
        if (QOpenGLContext::currentContext() == nullptr) return false;
        mpv_opengl_init_params initParams{[](void *, const char *name) {
            return reinterpret_cast<void *>(QOpenGLContext::currentContext()->getProcAddress(name));
        }, nullptr};
        // VA-API decodes into textures of this context only through the display that it belongs to.
        void *display = nullptr;
#if QT_CONFIG(wayland)
        if (const auto *wayland = qGuiApp->nativeInterface<QNativeInterface::QWaylandApplication>()) display = wayland->display();
#endif
        mpv_render_param params[] = {
            {MPV_RENDER_PARAM_API_TYPE, const_cast<char *>(MPV_RENDER_API_TYPE_OPENGL)},
            {MPV_RENDER_PARAM_OPENGL_INIT_PARAMS, &initParams},
            {display != nullptr ? MPV_RENDER_PARAM_WL_DISPLAY : MPV_RENDER_PARAM_INVALID, display},
            {MPV_RENDER_PARAM_INVALID, nullptr},
        };
        engine_ = engine;
        exists_ = engine_->createRenderContext(params);
#else
        Q_UNUSED(engine);
#endif
        return exists_;
    }

    void draw(const QOpenGLFramebufferObject &target)
    {
#ifdef BAANDER_QT_HAVE_MPV
        if (!exists_ || engine_ == nullptr) return;
        mpv_opengl_fbo fbo{static_cast<int>(target.handle()), target.width(), target.height(), 0};
        mpv_render_param params[] = {
            {MPV_RENDER_PARAM_OPENGL_FBO, &fbo},
            {MPV_RENDER_PARAM_INVALID, nullptr},
        };
        if (engine_->renderFrame(params)) engine_->reportFlip();
#else
        Q_UNUSED(target);
#endif
    }

    /** True when there was a context. */
    bool free()
    {
        if (!exists_.exchange(false)) return false;
        if (engine_ != nullptr) engine_->destroyRenderContext();
        return true;
    }

    /** From the main thread: freeIfLeft() is to free the context, unless create() comes first. */
    void leave() { leaving_ = true; }
    void freeIfLeft()
    {
        if (leaving_.exchange(false)) free();
    }

    playback::VideoPlaybackEngine *engine() const { return engine_; }
    bool exists() const { return exists_; }

private:
    QPointer<playback::VideoPlaybackEngine> engine_;
    std::atomic<bool> exists_ = false;
    std::atomic<bool> leaving_ = false;
};

namespace {

// The render thread may first finish a frame, for which a compositor can keep it waiting.
constexpr int kFreeTimeoutMs = 500;

/** Reports the end of a job, also of one that Qt drops because the window draws nothing. */
class FreeJob final : public QRunnable
{
public:
    FreeJob(std::shared_ptr<MpvVideoSurface::RenderContext> context, std::shared_ptr<QSemaphore> done)
        : context_(std::move(context))
        , done_(std::move(done))
    {
    }
    ~FreeJob() override { done_->release(); }

    void run() override { context_->freeIfLeft(); }

private:
    std::shared_ptr<MpvVideoSurface::RenderContext> context_;
    std::shared_ptr<QSemaphore> done_;
};

class SurfaceRenderer final : public QQuickFramebufferObject::Renderer
{
public:
    explicit SurfaceRenderer(std::shared_ptr<MpvVideoSurface::RenderContext> context)
        : context_(std::move(context))
    {
    }

    /** With the item or with the scene graph of its window; the main thread waits. */
    ~SurfaceRenderer() override
    {
        playback::VideoPlaybackEngine *engine = context_->engine();
        if (!context_->free() || engine == nullptr) return;
        QMetaObject::invokeMethod(engine, [engine] { engine->setRenderContextReady(false); }, Qt::QueuedConnection);
    }

    void synchronize(QQuickFramebufferObject *item) override { static_cast<MpvVideoSurface *>(item)->synchronizeContext(); }

    void render() override
    {
        if (const QOpenGLFramebufferObject *target = framebufferObject()) context_->draw(*target);
    }

private:
    std::shared_ptr<MpvVideoSurface::RenderContext> context_;
};

} // namespace

MpvVideoSurface::MpvVideoSurface(QQuickItem *parent)
    : QQuickFramebufferObject(parent)
    , context_(std::make_shared<RenderContext>())
{
    setFlag(QQuickItem::ItemHasContents, true);
    // The base class has already joined the window of the parent.
    if (window() != nullptr) followWindow(window());
}

MpvVideoSurface::~MpvVideoSurface()
{
    leaveContext();
}

playback::VideoPlaybackEngine *MpvVideoSurface::engine() const
{
    return engine_.data();
}

void MpvVideoSurface::setEngine(QObject *engineObject)
{
    if (engineObject_ == engineObject) return;
    leaveContext();
    if (engine_ != nullptr) disconnect(engine_, nullptr, this, nullptr);
    engineObject_ = engineObject;
    engine_ = qobject_cast<playback::VideoPlaybackEngine *>(engineObject);
    if (engine_ != nullptr) {
        connect(engine_, &playback::VideoPlaybackEngine::renderUpdateRequested, this,
                [this] { update(); }, Qt::QueuedConnection);
        connect(engine_, &playback::VideoPlaybackEngine::stateChanged, this,
                [this] { update(); }, Qt::QueuedConnection);
        connect(engine_, &playback::VideoPlaybackEngine::renderModeChanged, this,
                [this] { update(); }, Qt::QueuedConnection);
        connect(engine_, &playback::VideoPlaybackEngine::renderContextLeft, this, [this] {
            freeContext();
            // The context of another surface may have been in the way of this one's.
            update();
        });
        connect(engine_, &QObject::destroyed, this, [this] {
            engine_ = nullptr;
            engineObject_ = nullptr;
            emit engineChanged();
            update();
        });
    }
    emit engineChanged();
    update();
}

void MpvVideoSurface::setActive(bool active)
{
    if (active_ == active) return;
    active_ = active;
    updateDrawing();
    emit activeChanged();
}

QQuickFramebufferObject::Renderer *MpvVideoSurface::createRenderer() const
{
    return new SurfaceRenderer(context_);
}

void MpvVideoSurface::releaseResources()
{
    leaveContext();
    QQuickFramebufferObject::releaseResources();
}

void MpvVideoSurface::itemChange(ItemChange change, const ItemChangeData &value)
{
    QQuickFramebufferObject::itemChange(change, value);
    if (change == ItemSceneChange) followWindow(value.window);
    else if (change == ItemVisibleHasChanged) updateDrawing();
}

void MpvVideoSurface::followWindow(QQuickWindow *window)
{
    if (window_ != nullptr) disconnect(window_, nullptr, this, nullptr);
    window_ = window;
    // The renderer of the old window keeps the old one until that window draws again.
    context_ = std::make_shared<RenderContext>();
    if (window_ != nullptr) connect(window_, &QWindow::visibleChanged, this, &MpvVideoSurface::updateDrawing);
    updateDrawing();
}

void MpvVideoSurface::updateDrawing()
{
    const bool draws = active_ && isVisible() && window_ != nullptr && window_->isVisible();
    if (draws_ == draws) return;
    draws_ = draws;
    if (!draws_) leaveContext();
    update();
}

void MpvVideoSurface::synchronizeContext()
{
    if (!draws_ || engine_ == nullptr || !engine_->wantsRenderContext()) {
        context_->free();
        return;
    }
    if (!context_->create(engine_) || std::exchange(ready_, true)) return;
    QMetaObject::invokeMethod(this, [this] {
        if (!ready_ || engine_ == nullptr) return;
        // A window that is hidden or not shown yet takes its scene graph along, and mpv would end a film whose output cannot open.
        if (context_->exists()) return engine_->setRenderContextReady(true);
        ready_ = false;
        update();
    }, Qt::QueuedConnection);
}

void MpvVideoSurface::leaveContext()
{
    if (!ready_) return;
    if (engine_ != nullptr) engine_->setRenderContextReady(false);
    freeContext();
}

void MpvVideoSurface::freeContext()
{
    if (!std::exchange(ready_, false) || window_ == nullptr) return;
    context_->leave();
    const auto done = std::make_shared<QSemaphore>();
    window_->scheduleRenderJob(new FreeJob(context_, done), QQuickWindow::NoStage);
    done->tryAcquire(1, kFreeTimeoutMs);
}

} // namespace baander::app
