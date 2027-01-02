#include "desktop_fixture.h"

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

        // The session moves here first, and refuses another move until it has.
        QTRY_VERIFY(!desktop.session().isBusy());
        connect(&desktop.session(), &PlaybackSessionClient::failed, this, [](const QString &why) { qInfo() << "FAILED" << why; });
        connect(&desktop.session(), &PlaybackSessionClient::changed, this, [&desktop] { qInfo().noquote() << QDateTime::currentDateTime().toString("mm:ss.zzz") << "session busy" << desktop.session().isBusy() << "remote" << desktop.session().isRemote() << "music" << desktop.music().state(); });
        qInfo().noquote() << QDateTime::currentDateTime().toString("mm:ss.zzz") << "transfer to" << desktop.incarnationOf(u"Kitchen"_s);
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

    void aFilmPlayingHereIsTheSessionsAndGoesOnAtTheOtherDevice()
    {
        server_->addDevice(u"TV"_s, u"tv"_s);
        Desktop desktop(*server_, directory_->path());
        QVERIFY(desktop.joined());
        desktop.controller->playViewingItem(film());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"playing"_s);
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(server_->media.toObject().value(u"viewing"_s).toObject().value(u"titleId"_s).toString(), u"movie-arrival"_s);

        QTRY_VERIFY(!desktop.session().isBusy());
        desktop.session().transferTo(desktop.incarnationOf(u"TV"_s));
        QTRY_VERIFY(desktop.session().isRemote());
        QTRY_COMPARE(desktop.controller->videoEngine().state(), u"idle"_s);
        QTRY_VERIFY(!desktop.controller->playerOpen());
        QCOMPARE(server_->device(u"TV"_s)->observed, u"playing"_s);
    }

    void aRadioStationPlaysHereAndPausesTheOtherDevice()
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
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QVERIFY(desktop.music().isRadioActive());
        desktop.music().togglePause();
        QCOMPARE(desktop.music().state(), u"paused"_s);
        desktop.music().togglePause();
        QCOMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);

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
