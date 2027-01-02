#include "app/mpv_video_surface.h"

#include "playback/mpv_player.h"
#include "playback/video_playback_engine.h"

#include <QFile>
#include <QOpenGLContext>
#include <QQuickWindow>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <cmath>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::app;
using namespace baander::playback;

namespace {

/** Ten seconds, bright above and dark below. Without an output for its picture, mpv would end a file without sound. */
bool writeFilm(const QString &path)
{
    QFile file(path);
    if (!file.open(QIODevice::WriteOnly)) return false;
    file.write("YUV4MPEG2 W160 H90 F24:1 Ip A1:1 C420jpeg\n");
    const QByteArray frame = "FRAME\n" + QByteArray(160 * 45, '\xe0') + QByteArray(160 * 45, '\x10') + QByteArray(160 * 90 / 2, '\x80');
    for (int i = 0; i < 240; ++i) file.write(frame);
    return file.flush();
}

} // namespace

/** Needs a platform with OpenGL, which `offscreen` has not. */
class MpvVideoSurfaceTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.");
        if (QOpenGLContext context; !context.create()) QSKIP("This platform has no OpenGL.");
        QQuickWindow::setGraphicsApi(QSGRendererInterface::OpenGL);
        QVERIFY(directory_.isValid() && writeFilm(directory_.filePath(u"film.y4m"_s)));
    }

    void init()
    {
        engine_ = std::make_unique<VideoPlaybackEngine>();
        auto backend = std::make_unique<MpvPlayer>();
        player_ = backend.get();
        engine_->setBackend(std::move(backend));
        engine_->setMpvOptionOverrides({{u"config"_s, u"no"_s}, {u"hwdec"_s, u"no"_s}, {u"title"_s, u"Bånder"_s},
                                          {u"log-file"_s, qEnvironmentVariable("MPV_LOG")}, {u"msg-level"_s, u"all=v"_s}});
        engine_->setNativeWindowPossible(false);
        ended_ = std::make_unique<QSignalSpy>(player_, &MediaBackend::endFile);
        first_ = open();
        surface_ = new MpvVideoSurface(first_->contentItem());
        surface_->setSize(first_->size());
        surface_->setEngine(engine_.get());
        surface_->setActive(true);
        VideoPlaybackRequest request;
        request.videoId = u"video-arrival"_s;
        request.titleKind = u"movie"_s;
        request.titleId = u"movie-arrival"_s;
        request.localFile = directory_.filePath(u"film.y4m"_s);
        engine_->play(request);
        QTRY_VERIFY_WITH_TIMEOUT(draws(*first_), 5000);
        QCOMPARE(output(), u"libmpv"_s);
    }

    void cleanup()
    {
        first_.reset();
        engine_.reset();
    }

    void aHiddenWindowGivesTheContextBackAndShowsTheFilmAgain()
    {
        const double before = player_->position();
        first_->hide();
        QTRY_COMPARE(output(), u"null"_s);
        QTest::qWait(300);
        QVERIFY(player_->position() > before);
        first_->show();
        QTRY_VERIFY_WITH_TIMEOUT(draws(*first_), 5000);
        QCOMPARE(output(), u"libmpv"_s);
        goesOn();
    }

    void theFilmMovesToAnotherWindow()
    {
        const auto second = open();
        for (QQuickWindow *window : {second.get(), first_.get(), second.get()}) {
            surface_->setParentItem(window->contentItem());
            QTRY_VERIFY_WITH_TIMEOUT(draws(*window), 5000);
        }
        surface_->setParent(second->contentItem());
        first_.reset();
        QTest::qWait(200);
        QVERIFY(draws(*second));
        goesOn();
    }

    void aSecondSurfaceDrawsOnceTheFirstRests()
    {
        const auto second = open();
        auto *other = new MpvVideoSurface(second->contentItem());
        other->setSize(second->size());
        other->setEngine(engine_.get());
        surface_->setActive(false);
        other->setActive(true);
        QTRY_VERIFY_WITH_TIMEOUT(draws(*second), 5000);
        goesOn();
    }

    void aDestroyedWindowDoesNotTakeTheFilmWithIt()
    {
        first_.reset();
        QTRY_COMPARE(output(), u"null"_s);
        first_ = open();
        auto *next = new MpvVideoSurface(first_->contentItem());
        next->setSize(first_->size());
        next->setEngine(engine_.get());
        next->setActive(true);
        QTRY_VERIFY_WITH_TIMEOUT(draws(*first_), 5000);
        goesOn();
    }

private:
    std::unique_ptr<QQuickWindow> open()
    {
        auto window = std::make_unique<QQuickWindow>();
        window->setColor(Qt::black);
        window->resize(320, 180);
        window->show();
        return window;
    }

    bool draws(QQuickWindow &window) const
    {
        const QImage picture = window.grabWindow();
        qInfo() << "picture" << picture.size() << "vo" << output() << "position" << player_->position() << "engine" << engine_->state() << engine_->errorMessage();
        if (!picture.isNull()) qInfo() << picture.pixelColor(picture.width() / 2, picture.height() / 4) << picture.pixelColor(picture.width() / 2, picture.height() * 3 / 4);
        if (picture.isNull()) return false;
        const int middle = picture.width() / 2;
        return picture.pixelColor(middle, picture.height() / 4).lightness() > 128
            && picture.pixelColor(middle, picture.height() * 3 / 4).lightness() < 64;
    }

    QString output() const { return player_->propertyString(u"current-vo"_s); }

    /** The same file plays on. */
    void goesOn()
    {
        const double before = player_->position();
        QTRY_VERIFY_WITH_TIMEOUT(player_->position() > before + 0.2, 5000);
        QCOMPARE(ended_->size(), 0);
        QCOMPARE(engine_->state(), u"playing"_s);
    }

    QTemporaryDir directory_;
    std::unique_ptr<VideoPlaybackEngine> engine_;
    MpvPlayer *player_ = nullptr;
    std::unique_ptr<QSignalSpy> ended_;
    std::unique_ptr<QQuickWindow> first_;
    MpvVideoSurface *surface_ = nullptr;
};

QTEST_MAIN(MpvVideoSurfaceTest)
#include "tst_mpv_video_surface.moc"
