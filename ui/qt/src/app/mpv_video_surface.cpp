#include "app/mpv_video_surface.h"

#include "playback/video_playback_engine.h"

#include <QMetaObject>
#include <QOpenGLContext>
#include <QOpenGLFramebufferObject>
#include <QQuickWindow>

#ifdef BAANDER_QT_HAVE_MPV
#include <mpv/render.h>
#include <mpv/render_gl.h>
#endif

#include <utility>

namespace baander::app {

namespace {

#ifdef BAANDER_QT_HAVE_MPV
void *getProcAddress(void *, const char *name)
{
    QOpenGLContext *context = QOpenGLContext::currentContext();
    if (context == nullptr || name == nullptr) return nullptr;
    return reinterpret_cast<void *>(context->getProcAddress(name));
}
#endif

class SurfaceRenderer final : public QQuickFramebufferObject::Renderer
{
public:
    SurfaceRenderer() = default;
    ~SurfaceRenderer() override
    {
        if (engine_ != nullptr && ownsContext_) engine_->destroyRenderContext();
    }

    void synchronize(QQuickFramebufferObject *item) override
    {
        auto *surface = static_cast<MpvVideoSurface *>(item);
        engine_ = surface->engine();
        active_ = surface->isActive() && surface->isVisible() && surface->window() != nullptr;
    }

    void render() override
    {
#ifdef BAANDER_QT_HAVE_MPV
        QOpenGLContext *context = QOpenGLContext::currentContext();
        if (engine_ == nullptr || context == nullptr) return;
        if (!active_ || !engine_->usesRenderContext()) {
            if (ownsContext_ && boundContext_ == context) {
                engine_->destroyRenderContext();
                ownsContext_ = false;
                boundContext_ = nullptr;
            }
            return;
        }
        if (!ownsContext_) {
            mpv_opengl_init_params initParams{&getProcAddress, nullptr};
            mpv_render_param createParams[] = {
                {MPV_RENDER_PARAM_API_TYPE, const_cast<char *>(MPV_RENDER_API_TYPE_OPENGL)},
                {MPV_RENDER_PARAM_OPENGL_INIT_PARAMS, &initParams},
                {MPV_RENDER_PARAM_INVALID, nullptr},
            };
            if (!engine_->createRenderContext(createParams)) return;
            ownsContext_ = true;
            boundContext_ = context;
        }
        if (boundContext_ != context) return;
        QOpenGLFramebufferObject *fbo = framebufferObject();
        if (fbo == nullptr) return;
        mpv_opengl_fbo mpvFbo{static_cast<int>(fbo->handle()), fbo->width(), fbo->height(), 0};
        int flipY = 1;
        mpv_render_param renderParams[] = {
            {MPV_RENDER_PARAM_OPENGL_FBO, &mpvFbo},
            {MPV_RENDER_PARAM_FLIP_Y, &flipY},
            {MPV_RENDER_PARAM_INVALID, nullptr},
        };
        if (engine_->renderFrame(renderParams)) engine_->reportFlip();
#else
        Q_UNUSED(active_);
#endif
    }

private:
    QPointer<playback::VideoPlaybackEngine> engine_;
    QOpenGLContext *boundContext_ = nullptr;
    bool active_ = false;
    bool ownsContext_ = false;
};

} // namespace

MpvVideoSurface::MpvVideoSurface(QQuickItem *parent)
    : QQuickFramebufferObject(parent)
{
    setFlag(QQuickItem::ItemHasContents, true);
}

MpvVideoSurface::~MpvVideoSurface() = default;

playback::VideoPlaybackEngine *MpvVideoSurface::engine() const
{
    return engine_.data();
}

void MpvVideoSurface::setEngine(QObject *engineObject)
{
    if (engineObject_ == engineObject) return;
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
    emit activeChanged();
    update();
}

QQuickFramebufferObject::Renderer *MpvVideoSurface::createRenderer() const
{
    return new SurfaceRenderer();
}

} // namespace baander::app
