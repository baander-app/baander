#include "desktop_fixture.h"

#include "app/now_playing.h"

#include <QBuffer>
#include <QImage>

using baander::platform::MediaState;
using Status = baander::platform::MediaState::Status;

namespace {

QByteArray picture(const QColor &color)
{
    QImage image(1024, 768, QImage::Format_RGB32);
    image.fill(color);
    QByteArray bytes;
    QBuffer buffer(&bytes);
    image.save(&buffer, "PNG");
    return bytes;
}

} // namespace

class NowPlayingTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
    }

    void cleanup() { server_.reset(); }

    void musicIsShownAndControlled()
    {
        Desktop desktop(*server_, directory_->path());
        serve({{"/api/albums/album-1/cover", picture(Qt::red)}});
        NowPlaying player(desktop.controller.get());
        QVERIFY(desktop.playAlbum());
        QTRY_COMPARE(player.state().status, Status::Playing);
        QCOMPARE(player.state().title, u"One"_s);
        QCOMPARE(player.state().artist, u"ABBA"_s);
        QCOMPARE(player.state().album, u"Gold"_s);
        QCOMPARE(player.state().duration, 180.0);
        QVERIFY(player.state().canSkip);
        QVERIFY(player.state().canSeek);
        QTRY_VERIFY(!player.state().artwork.isEmpty());
        const QImage artwork(player.state().artwork);
        QCOMPARE(artwork.size(), QSize(512, 384));
        QCOMPARE(artwork.pixelColor(5, 5), QColor(Qt::red));

        player.seekBy(10);
        QCOMPARE(player.position(), 10.0);
        player.seek(500);
        QCOMPARE(player.position(), 180.0);
        player.seekBy(-500);
        QCOMPARE(player.position(), 0.0);

        const QString first = player.state().id;
        player.next();
        QTRY_COMPARE(player.state().title, u"Two"_s);
        QVERIFY(player.state().id != first);
        player.pause();
        QTRY_COMPARE(player.state().status, Status::Paused);
        QCOMPARE(desktop.music().state(), u"paused"_s);
        player.togglePause();
        QTRY_COMPARE(player.state().status, Status::Playing);
        player.setVolume(0.4);
        QTRY_COMPARE(player.state().volume, 0.4);
        QCOMPARE(desktop.music().volume(), 0.4);
    }

    void onlyAJumpIsAnnounced()
    {
        Desktop desktop(*server_, directory_->path());
        NowPlaying player(desktop.controller.get());
        QVERIFY(desktop.playAlbum());
        QTRY_COMPARE(player.state().status, Status::Playing);
        QSignalSpy jumps(&player, &NowPlaying::positionJumped);
        desktop.music().seek(0.5);
        QCOMPARE(jumps.size(), 0);
        desktop.music().seek(60);
        QCOMPARE(jumps.size(), 1);
    }

    void radioShowsTheStationAndOffersNoSeek()
    {
        Desktop desktop(*server_, directory_->path());
        NowPlaying player(desktop.controller.get());
        QVERIFY(desktop.playAlbum());
        // The station has its own host, here another port of the same one.
        LocalHttpServer station;
        QByteArray credentials;
        station.setHandler([&credentials](const LocalHttpServer::Request &request) {
            credentials = request.headers.value("authorization") + request.headers.value("dpop");
            return LocalHttpServer::Response{200, {{"Content-Type", "image/png"}}, picture(Qt::green)};
        });
        QVERIFY(desktop.music().playRadioStream(u"https://radio.baander.app/stream"_s, u"Nova"_s, u"station-1"_s,
                                                station.baseUrl().resolved(QUrl(u"/logo.png"_s)).toString()));
        QTRY_COMPARE(player.state().title, u"Nova"_s);
        QCOMPARE(player.state().artist, u"Radio"_s);
        QCOMPARE(player.state().status, Status::Playing);
        QCOMPARE(player.state().duration, 0.0);
        QVERIFY(!player.state().canSeek);
        QVERIFY(!player.state().canSkip);
        QTRY_VERIFY(!player.state().artwork.isEmpty());
        QCOMPARE(QImage(player.state().artwork).pixelColor(5, 5), QColor(Qt::green));
        QCOMPARE(credentials, QByteArray());

        player.next();
        player.seekBy(10);
        QCOMPARE(desktop.music().radioStationId(), u"station-1"_s);
        QCOMPARE(desktop.music().position(), 0.0);
        player.pause();
        QTRY_COMPARE(player.state().status, Status::Paused);
        player.play();
        QTRY_COMPARE(player.state().status, Status::Playing);
    }

    void aFilmIsShownAndControlled()
    {
        Desktop desktop(*server_, directory_->path());
        serve({{"/api/images/poster-1/file", picture(Qt::blue)}}, u"/api/images/poster-1/file"_s);
        NowPlaying player(desktop.controller.get());
        QVERIFY(desktop.playAlbum());
        desktop.controller->playViewingItem(film());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"playing"_s);
        QTRY_COMPARE(player.state().title, u"Arrival"_s);
        QCOMPARE(player.state().status, Status::Playing);
        QVERIFY(!player.state().canSkip);
        QVERIFY(player.state().canSeek);
        QTRY_VERIFY(!player.state().artwork.isEmpty());
        QCOMPARE(QImage(player.state().artwork).pixelColor(5, 5), QColor(Qt::blue));

        player.seek(60);
        QCOMPARE(desktop.controller->videoEngine().position(), 60.0);
        player.pause();
        QCOMPARE(desktop.controller->videoEngine().state(), u"paused"_s);
        QTRY_COMPARE(player.state().status, Status::Paused);
        player.play();
        QCOMPARE(desktop.controller->videoEngine().state(), u"playing"_s);
    }

private:
    /** Answers these paths with pictures for a signed-in request, and gives the film this poster. */
    void serve(const QHash<QByteArray, QByteArray> &pictures, const QString &poster = {})
    {
        server_->others = [pictures, poster](const LocalHttpServer::Request &request) {
            if (pictures.contains(request.path) && request.headers.contains("authorization")) {
                return LocalHttpServer::Response{200, {{"Content-Type", "image/png"}}, pictures.value(request.path)};
            }
            if (request.path == u"/api/movies/movie-arrival"_s) {
                return jsonResponse(200, {{u"data"_s, QJsonObject{{u"title"_s, u"Arrival"_s}, {u"posterUrl"_s, poster}}}});
            }
            return mediaFixtureHandler(request);
        };
    }

    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
};

QTEST_GUILESS_MAIN(NowPlayingTest)
#include "tst_now_playing.moc"
