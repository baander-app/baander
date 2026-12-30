#include "desktop_fixture.h"

#include "app/now_playing.h"

#include <QBuffer>
#include <QImage>

using baander::platform::MediaState;
namespace client = baander::client;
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

    void aBookHasNamesForItsControls()
    {
        Desktop desktop(*server_, directory_->path());
        server_->others = bookHandler;
        AppController &controller = *desktop.controller;
        client::Registry names;
        controller.addSpokenNames(names);
        const auto call = [&names](std::string_view name, client::Json parameters = {}) {
            std::optional<client::NamedOutcome> outcome;
            const client::Connection called = names.call(name, {.parameters = std::move(parameters)}, [&](const client::NamedOutcome &answer) { outcome = answer; });
            const bool answered = QTest::qWaitFor([&] { return outcome.has_value(); });
            return answered && *outcome ? (*outcome)->value : client::Json("failed");
        };
        QVERIFY(desktop.playAlbum());
        desktop.music().seek(42);
        QSignalSpy positions(&controller, &AppController::playingPositionChanged);
        QVERIFY(call("spoken.start", client::Json::object({{"item", "book-1"}})).isNull());
        const client::SpokenPlayer &spoken = controller.spokenPlayer();
        QTRY_COMPARE(spoken.state(), client::MusicState::Playing);
        QTRY_COMPARE(controller.nowPlaying().value(u"kind"_s).toString(), u"spoken"_s);
        QCOMPARE(controller.nowPlaying().value(u"chapter"_s).toString(), u"Chapter 2"_s);
        QCOMPARE(controller.playingPosition(), 1500.0);
        QVERIFY(!positions.isEmpty());
        QCOMPARE(call("spoken")["rate"].number(), 1.25);

        call("spoken.skipForward");
        QCOMPARE(controller.playingPosition(), 1530.0);
        controller.playPrevious();
        QCOMPARE(controller.playingPosition(), 1200.0);
        controller.playNext();
        QCOMPARE(controller.playingPosition(), 2400.0);
        controller.seekPlaying(10);
        QCOMPARE(controller.playingPosition(), 10.0);
        controller.togglePlaying();
        QCOMPARE(spoken.state(), client::MusicState::Paused);

        call("spoken.returnToMusic");
        QTRY_COMPARE(controller.nowPlaying().value(u"title"_s).toString(), u"One"_s);
        QCOMPARE(controller.playingPosition(), 42.0);
        QCOMPARE(desktop.music().state(), u"paused"_s);
    }

    void timeStandsStillWhileTheServerPreparesABook()
    {
        Desktop desktop(*server_, directory_->path());
        bool isPreparing = true;
        server_->others = [&](const LocalHttpServer::Request &request) {
            if (!isPreparing || request.path != u"/api/stream/delivery"_s) return bookHandler(request);
            const QJsonObject asked = QJsonDocument::fromJson(request.body).object();
            return jsonResponse(200, QJsonObject{{u"requestId"_s, asked.value(u"requestId"_s)}, {u"kind"_s, u"encoded"_s}, {u"url"_s, QJsonValue()}});
        };
        NowPlaying player(desktop.controller.get());
        desktop.controller->spokenPlayer().start("book-1", 1500, 1.25, false);
        QTRY_VERIFY(desktop.controller->spokenPlayer().isPreparing());
        QTRY_COMPARE(player.state().status, Status::Playing);
        QCOMPARE(player.state().rate, 1.25);
        QCOMPARE(player.state().pace, 0.0);
        isPreparing = false;
        QTRY_COMPARE_WITH_TIMEOUT(player.state().pace, 1.25, 15'000);
        player.pause();
        QTRY_COMPARE(player.state().pace, 0.0);
    }

    void aBookKeepsItsPlaceWhenTheAppEndsWithoutTheServer()
    {
        QStringList places;
        bool isAway = false;
        const auto answer = [&](const LocalHttpServer::Request &request) {
            if (request.path == u"/api/audiobooks/book-1/position"_s) {
                if (isAway) return jsonResponse(503, {});
                const QJsonObject body = QJsonDocument::fromJson(request.body).object();
                places.append(QString::fromUtf8(request.method) + u' ' + body.value(u"file"_s).toString() + u' ' + QString::number(body.value(u"offsetMs"_s).toInt()));
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}});
            }
            return bookHandler(request);
        };
        {
            Desktop desktop(*server_, directory_->path());
            server_->others = answer;
            auto backend = std::make_unique<FakeMusicBackend>();
            FakeMusicBackend *mpv = backend.get();
            desktop.music().setBackend(std::move(backend));
            QVERIFY(desktop.playBook());
            isAway = true;
            mpv->emitPosition(1540);
            QSignalSpy finished(desktop.controller.get(), &AppController::shutdownFinished);
            desktop.controller->shutdown();
            QTRY_COMPARE(finished.size(), 1);
        }
        QVERIFY(places.isEmpty());
        isAway = false;
        Desktop later(*server_, directory_->path());
        server_->others = answer;
        QTRY_COMPARE(places, QStringList{u"PUT part-1 1540000"_s});
    }

    void whatWasHeardGoesOutBeforeAMemberIsSignedOut()
    {
        QStringList places;
        Desktop desktop(*server_, directory_->path());
        server_->others = [&](const LocalHttpServer::Request &request) {
            if (request.path != u"/api/audiobooks/book-1/position"_s) return bookHandler(request);
            places.append(QString::number(QJsonDocument::fromJson(request.body).object().value(u"offsetMs"_s).toInt()));
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}});
        };
        auto backend = std::make_unique<FakeMusicBackend>();
        FakeMusicBackend *mpv = backend.get();
        desktop.music().setBackend(std::move(backend));
        QVERIFY(desktop.playBook());
        mpv->emitPosition(1512);
        QVERIFY(places.isEmpty());
        desktop.controller->handleDesktopSigningOut();
        QTRY_COMPARE(places, QStringList{u"1512000"_s});
    }

    void howFarAFilmWasWatchedGoesOutBeforeAMemberIsSignedOut()
    {
        QStringList places;
        Desktop desktop(*server_, directory_->path());
        server_->others = [&](const LocalHttpServer::Request &request) {
            if (request.path != u"/api/activity/videos/video-movie-arrival/progress"_s) return mediaFixtureHandler(request);
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            places.append(body.value(u"action"_s).toString() + u' ' + QString::number(body.value(u"positionSeconds"_s).toDouble()));
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}});
        };
        desktop.controller->playViewingItem(film());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"playing"_s);
        QTRY_VERIFY(FakeVideoBackend::latest != nullptr);
        FakeVideoBackend::latest->emitPosition(312);
        QVERIFY(places.isEmpty());
        desktop.controller->handleDesktopSigningOut();
        QTRY_COMPARE(places, QStringList{u"pause 312"_s});
        // The film ends with the session, and that is no second report.
        desktop.controller->setDesktopSession(nullptr, {}, nullptr, {});
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"idle"_s);
        QTest::qWait(50);
        QCOMPARE(places.size(), 1);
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
