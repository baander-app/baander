#include "app_test_fixture.h"

#include "../core/fake_playback_server.h"

#include <memory>

namespace {

const auto kAccount = u"https://music.baander.app member-a"_s;

/** The desktop program with its real engines on fake backends, signed in and in desktop mode. */
struct Desktop
{
    FileKeyStore keys;
    ApiClient api;
    LiveSocket socket;
    /** The TV side has its own server, or its members would register on the desktop account's session. */
    FakeSessionServer members{{}};
    std::unique_ptr<AppController> controller;

    Desktop(FakePlaybackServer &server, const QString &directory)
        : keys(QDir(directory).filePath(u"desktop-keys"_s))
        , socket(&api)
    {
        server.others = [](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request); };
        auto key = keys.load(u"desktop-key"_s);
        if (key == nullptr) key = keys.create(u"desktop-key"_s);
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_desktop_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-desktop"_s;
        tokens.refreshToken = u"refresh-desktop"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
        socket.setWebSocketUrl(server.webSocketUrl());
        socket.setReconnectPolicy(10, 10);
        socket.start();

        controller = std::make_unique<AppController>(fixtureOptions(directory, members));
        controller->musicEngine().setLoudnessMeasurer(nullptr);
        controller->musicEngine().setQueueDirectory(QDir(directory).filePath(u"queues"_s));
        controller->setDesktopSession(&api, kAccount, &socket);
        controller->setDesktopMode(true);
    }

    PlaybackSessionClient &session() { return controller->playbackSession(); }
    MusicEngine &music() { return controller->musicEngine(); }
    PlaybackQueue &queue() { return controller->playbackQueue(); }
    bool joined() { return QTest::qWaitFor([this] { return session().isConnected(); }); }

    bool playAlbum()
    {
        return queue().startPlaylist(u"album"_s, u"Gold"_s,
                                     {QVariantMap(songJson(u"song-1"_s, u"One"_s).toVariantMap()),
                                      QVariantMap(songJson(u"song-2"_s, u"Two"_s).toVariantMap())}, 0)
               && QTest::qWaitFor([this] { return music().state() == u"playing"_s; });
    }

    QString incarnationOf(const QString &name)
    {
        for (const QVariant &value : session().destinations()) {
            if (value.toMap().value(u"name"_s).toString() == name) return value.toMap().value(u"incarnationId"_s).toString();
        }
        return {};
    }
};

QVariantMap film()
{
    return {
        {u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s}, {u"videoId"_s, u"video-movie-arrival"_s},
        {u"title"_s, u"Arrival"_s}, {u"positionSeconds"_s, 300.0},
    };
}

} // namespace

class DesktopDestinationsTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
    }

    void cleanup() { server_.reset(); }

    void musicMovesToAnotherDeviceAndComesBack()
    {
        server_->addDevice(u"Kitchen"_s);
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QVERIFY(desktop.playAlbum());
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(server_->queue, (QJsonArray{u"song-1"_s, u"song-2"_s}));

        desktop.session().transferTo(desktop.incarnationOf(u"Kitchen"_s));
        QTRY_VERIFY(desktop.session().isRemote());
        QTRY_COMPARE(desktop.music().state(), u"idle"_s);
        QTRY_VERIFY(!desktop.session().isBusy());
        // The bar and the queue panel show the other device's track.
        QCOMPARE(desktop.queue().currentTitle(), u"One"_s);
        QVERIFY(desktop.queue().isPlaying());

        // The buttons control the other device and leave the engines alone.
        desktop.music().next();
        QTRY_COMPARE(server_->index, 1);
        QTRY_COMPARE(desktop.queue().currentIndex(), 1);
        desktop.music().togglePause();
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QTRY_VERIFY(!desktop.queue().isPlaying());
        QCOMPARE(desktop.music().state(), u"idle"_s);

        server_->device(u"Kitchen"_s)->position = 64;
        QTRY_VERIFY(!desktop.session().isBusy());
        desktop.session().playHere();
        QTRY_VERIFY(server_->clientIsActive());
        QTRY_COMPARE(desktop.music().state(), u"paused"_s);
        QCOMPARE(desktop.music().currentIndex(), 1);
        QCOMPARE(desktop.music().position(), 64.0);
        QCOMPARE(desktop.controller->playbackAuthority().owner(), PlaybackAuthority::Owner::Local);
        desktop.music().togglePause();
        QTRY_COMPARE(server_->desired, u"playing"_s);
        QCOMPARE(server_->active, server_->client()->incarnationId);
    }

    void aFilmChosenWhileAnotherDevicePlaysOpensThere()
    {
        server_->addDevice(u"TV"_s, u"tv"_s);
        server_->playOn(u"TV"_s, {u"song-1"_s}, 0, 10);
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QTRY_VERIFY(desktop.session().isRemote());

        desktop.controller->playViewingItem(film());
        QTRY_COMPARE(server_->media.toObject().value(u"publicId"_s).toString(), u"video-movie-arrival"_s);
        QCOMPARE(server_->position, 300.0);
        QTRY_COMPARE(desktop.session().remoteKind(), u"video"_s);
        QVERIFY(!desktop.controller->playerOpen());
        QCOMPARE(desktop.controller->videoEngine().state(), u"idle"_s);
    }

    void aFilmPlayingHereIsTheSessionsAndGoesOnAtTheOtherDevice()
    {
        server_->addDevice(u"TV"_s, u"tv"_s);
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        desktop.controller->playViewingItem(film());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"playing"_s);
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(server_->media.toObject().value(u"viewing"_s).toObject().value(u"titleId"_s).toString(), u"movie-arrival"_s);

        desktop.session().transferTo(desktop.incarnationOf(u"TV"_s));
        QTRY_VERIFY(desktop.session().isRemote());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"idle"_s);
        QTRY_VERIFY(!desktop.controller->playerOpen());
        QCOMPARE(server_->device(u"TV"_s)->observed, u"playing"_s);
    }

    void aRadioStationPlaysHereBesideTheOtherDevice()
    {
        server_->addDevice(u"Kitchen"_s);
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QVERIFY(desktop.playAlbum());
        desktop.music().stop();
        QTRY_VERIFY(server_->active.isEmpty());
        server_->playOn(u"Kitchen"_s, {u"song-1"_s}, 0, 10);
        QTRY_COMPARE(desktop.queue().queue().size(), 1);

        QVERIFY(desktop.music().playRadioStream(u"https://radio.baander.app/stream"_s, u"Radio"_s, u"station-1"_s));
        QVERIFY(!desktop.session().isRemote());
        QCOMPARE(desktop.controller->playbackAuthority().owner(), PlaybackAuthority::Owner::Local);
        QCOMPARE(desktop.queue().sourceTitle(), u"Gold"_s);
        desktop.music().togglePause();
        QCOMPARE(desktop.music().state(), u"paused"_s);
        QCOMPARE(server_->device(u"Kitchen"_s)->observed, u"playing"_s);

        desktop.music().stop();
        QTRY_VERIFY(desktop.session().isRemote());
        QTRY_COMPARE(desktop.queue().queue().size(), 1);
    }

    void aRestartBringsTheInterruptedTrackBack()
    {
        {
            Desktop desktop(*server_, directory_->path());
            QVERIFY(desktop.joined());
            QVERIFY(desktop.playAlbum());
            QTRY_VERIFY(server_->clientIsActive() && !desktop.session().isBusy());
            desktop.music().seek(30);
        }
        server_->lapseClient();
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QTRY_COMPARE(desktop.music().state(), u"paused"_s);
        QCOMPARE(desktop.queue().currentTitle(), u"One"_s);
        QCOMPARE(desktop.music().position(), 30.0);
        QTRY_VERIFY(server_->clientIsActive());
    }

    void tvModeLeavesTheDesktopAccountsSession()
    {
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QVERIFY(desktop.playAlbum());
        QTRY_VERIFY(server_->clientIsActive() && !desktop.session().isBusy());

        desktop.controller->setDesktopMode(false);
        QVERIFY(!desktop.session().isConnected());
        QTRY_VERIFY(server_->active.isEmpty());
        QCOMPARE(desktop.controller->playbackAuthority().owner(), PlaybackAuthority::Owner::Local);
        desktop.controller->setDesktopMode(true);
        QVERIFY(desktop.joined());
        QCOMPARE(desktop.queue().currentTitle(), u"One"_s);
    }

    void closingTheProgramReportsThePosition()
    {
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        QVERIFY(desktop.playAlbum());
        QTRY_VERIFY(server_->clientIsActive() && !desktop.session().isBusy());
        desktop.music().seek(50);

        desktop.controller->shutdown();
        QTRY_VERIFY(desktop.controller->shutdownComplete());
        QVERIFY(server_->active.isEmpty());
        QCOMPARE(server_->position, 50.0);
        QCOMPARE(server_->media.toObject().value(u"publicId"_s).toString(), u"song-1"_s);
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
};

QTEST_GUILESS_MAIN(DesktopDestinationsTest)
#include "tst_desktop_destinations.moc"
