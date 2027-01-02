#include "app_test_fixture.h"

#include "core/box_config.h"
#include "../input/fake_input_sources.h"

#include "../private_file.h"

#include <QFile>
#include <QFileInfo>

#include <memory>

namespace {

void signIn(ApiClient &api, FileKeyStore &keys, const FakeSessionServer &server, const QString &account = u"desktop"_s)
{
    const auto key = keys.create(account + u"-key"_s);
    if (key == nullptr) qFatal("Could not create the desktop key.");
    api.setBaseUrl(server.baseUrl());
    api.setClientId(u"baander_desktop_001"_s);
    api.setDpopKey(key);
    TokenPair tokens;
    tokens.accessToken = u"access-"_s + account;
    tokens.refreshToken = u"refresh-"_s + account;
    tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
    api.setTokens(tokens);
}

QVariantList twoSongs()
{
    return playlistJson().value(u"songs"_s).toArray().toVariantList();
}

} // namespace

class AppControllerTest : public QObject
{
    Q_OBJECT

private slots:
    void startupSignsInRoutesThroughPickerAndOpensShell()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({});
        bool approved = false;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request, &approved);
        };

        AppOptions options = fixtureOptions(directory.path(), server);
        AppController controller(options);
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QSet<QString> registered;
        connect(&controller.memberStore(), &MemberStore::membersChanged, this, [&] {
            for (const Member &member : controller.memberStore().members()) {
                if (registered.contains(member.id)) continue;
                registered.insert(member.id);
                server.addMember(member.id, u"access-new"_s);
            }
        });
        QSignalSpy signedInSpy(&controller, &AppController::memberSignedIn);
        QCOMPARE(controller.route(), u"signIn"_s);
        QVERIFY(controller.deviceFlow().stateName() == u"requesting"_s
                || controller.deviceFlow().stateName() == u"waiting"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.deviceFlow().stateName() == u"waiting"_s, 5000);
        QCOMPARE(controller.deviceFlow().userCode(), u"BCDF-GHJK"_s);
        QTimer::singleShot(30, this, [&approved] { approved = true; });

        QTRY_VERIFY_WITH_TIMEOUT(controller.memberStore().count() == 1, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"picker"_s, 5000);
        QCOMPARE(controller.activeMemberId(), QString());
        QCOMPARE(controller.pickerEntries().size(), 1);
        QVERIFY(signedInSpy.count() >= 1);
        const Member member = controller.memberStore().members().first();
        QCOMPARE(member.displayName, u"New Member"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(member.id) != nullptr, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(member.id)->isRegistered(), 5000);

        QSignalSpy switchSpy(&controller, &AppController::memberSwitchFinished);
        controller.activateMember(member.id);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QCOMPARE(controller.activeMemberId(), member.id);
        QTRY_VERIFY_WITH_TIMEOUT(switchSpy.count() >= 1, 5000);
        QVERIFY(switchSpy.last().at(0).toBool());
    }

    void pickerPinAndMemberSwitchReleasesPreviousSession()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };

        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QCOMPARE(controller.route(), u"picker"_s);
        QCOMPARE(controller.pickerEntries().size(), 2);

        QVERIFY(controller.pinStore().setPin(u"member-b"_s, u"2468"_s).ok());

        QSignalSpy pinSpy(&controller, &AppController::pickerPinResult);
        controller.submitPickerPin(u"member-b"_s, u"0000"_s);
        QCOMPARE(pinSpy.count(), 1);
        QCOMPARE(pinSpy.last().at(0).toBool(), false);
        QVERIFY(pinSpy.last().at(1).toString().contains(u"incorrect"_s, Qt::CaseInsensitive));
        QCOMPARE(pinSpy.last().at(2).toInt(), 4);
        controller.submitPickerPin(u"member-b"_s, u"2468"_s);
        QCOMPARE(pinSpy.count(), 2);
        QCOMPARE(pinSpy.last().at(0).toBool(), true);

        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s) != nullptr, 5000);
        MemberLiveSession *sessionA = controller.liveSessions().session(u"member-a"_s);
        MemberLiveSession *sessionB = controller.liveSessions().session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(sessionA->isRegistered() && sessionB->isRegistered(), 5000);
        const QString oldIncarnation = sessionA->endpoint()->endpoint().incarnationId;
        const int epochA = sessionA->endpoint()->endpoint().epoch;
        server.setPlaying(u"member-a"_s, QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-1"_s}}, 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(
            sessionA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString() == oldIncarnation, 5000);

        controller.activateMember(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.activeMemberId() == u"member-b"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(server.closeReports.size() == 1, 5000);
        QCOMPARE(server.closeReports.first().memberId, u"member-a"_s);
        QCOMPARE(server.closeReports.first().body.value(u"incarnationId"_s).toString(), oldIncarnation);
        QVERIFY(!server.controls.isEmpty());
        QCOMPARE(server.controls.first().memberId, u"member-a"_s);
        QCOMPARE(server.controls.first().action, u"stop"_s);
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-a"_s, u"stop"_s, u"stopped"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(sessionA->endpoint()->endpoint().epoch == epochA + 1, 5000);
        QVERIFY(sessionA->endpoint()->endpoint().incarnationId != oldIncarnation);
        QVERIFY(sessionB->isRegistered());
        QCOMPARE(controller.pinStore().verifyPin(u"member-b"_s, u"2468"_s).ok(), true);
    }

    void theSettingsAreThoseOfTheMemberWhoListens()
    {
        QTemporaryDir directory;
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request); };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.settingsMember().isEmpty());

        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
        QCOMPARE(controller.settingsMember().value(u"displayName"_s).toString(), u"Alice"_s);
        QVERIFY(!controller.settingsHasPin());
        QSignalSpy results(&controller, &AppController::memberSettingsPinResult);
        controller.setMemberPin(u"12"_s);
        QCOMPARE(results.last().at(0).toBool(), false);
        QCOMPARE(results.last().at(1).toString(), u"A PIN is 4 to 12 digits."_s);
        controller.setMemberPin(u"2468"_s);
        QCOMPARE(results.last().at(0).toBool(), true);
        QVERIFY(controller.settingsHasPin());
        controller.changeMemberPin(u"0000"_s, u"1357"_s);
        QCOMPARE(results.last().at(0).toBool(), false);
        QCOMPARE(results.last().at(2).toInt(), 4);
        controller.changeMemberPin(u"2468"_s, u"1357"_s);
        QVERIFY(controller.pinStore().verifyPin(u"member-a"_s, u"1357"_s).ok());

        controller.activateMember(u"member-b"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.settingsMember().value(u"displayName"_s).toString(), u"Bob"_s, 5000);
        QVERIFY(!controller.settingsHasPin());
    }

    void aSignInCanBeGivenUp()
    {
        QTemporaryDir directory;
        FakeSessionServer server({});
        bool approved = false;
        server.extraHandler = [&approved](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request, &approved); };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QCOMPARE(controller.route(), u"signIn"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.deviceFlow().stateName(), u"waiting"_s, 5000);

        controller.cancelSignIn();
        QCOMPARE(controller.route(), u"picker"_s);
        QCOMPARE(controller.deviceFlow().stateName(), u"idle"_s);
        QVERIFY(controller.userCode().isEmpty());

        controller.addMemberRequested();
        QCOMPARE(controller.route(), u"signIn"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.deviceFlow().stateName(), u"waiting"_s, 5000);
    }

    void aNewMemberIsChosenInThePickerWhileSomebodyListens()
    {
        QTemporaryDir directory;
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        bool approved = false;
        server.extraHandler = [&approved](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request, &approved); };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);

        controller.openPicker();
        controller.addMemberRequested();
        QTRY_COMPARE_WITH_TIMEOUT(controller.deviceFlow().stateName(), u"waiting"_s, 5000);
        approved = true;
        QTRY_COMPARE_WITH_TIMEOUT(controller.memberStore().count(), 2, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"picker"_s, 5000);
        QCOMPARE(controller.activeMemberId(), u"member-a"_s);
    }

    void aMemberIsSignedOutOfThisDevice()
    {
        QTemporaryDir directory;
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        QStringList revoked;
        bool reachable = false;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path != u"/api/oauth/revoke"_s) return mediaFixtureHandler(request);
            if (!reachable) return jsonResponse(500, QJsonObject{{u"message"_s, u"The server has a fault."_s}});
            revoked += QJsonDocument::fromJson(request.body).object().value(u"token"_s).toString();
            return noContent();
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.pinStore().setPin(u"member-a"_s, u"2468"_s).ok());
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);

        QSignalSpy finished(&controller, &AppController::memberSwitchFinished);
        controller.signOutMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(finished.count(), 1, 5000);
        QCOMPARE(finished.last().at(0).toBool(), false);
        QVERIFY(!finished.last().at(1).toString().isEmpty());
        QCOMPARE(controller.memberStore().count(), 2);
        QCOMPARE(controller.route(), u"picker"_s);

        reachable = true;
        controller.signOutMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(finished.count(), 2, 5000);
        QCOMPARE(finished.last().at(0).toBool(), true);
        QCOMPARE(revoked, QStringList{u"refresh-member-a"_s});
        QVERIFY(!controller.memberStore().find(u"member-a"_s));
        QVERIFY(!controller.pinStore().hasPin(u"member-a"_s));

        controller.signOutMember(u"member-b"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.memberStore().count(), 0, 5000);
        QCOMPARE(controller.route(), u"picker"_s);
    }

    void aForgottenPinGoesOnlyWithTheApprovalOfItsMember()
    {
        QTemporaryDir directory;
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        bool approved = false;
        QString account = u"subject-somebody-else"_s;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path != u"/api/auth/me"_s) return mediaFixtureHandler(request, &approved);
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"publicId"_s, account}, {u"name"_s, u"Alice"_s}}}});
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.pinStore().setPin(u"member-a"_s, u"2468"_s).ok());
        QSignalSpy forgotten(&controller, &AppController::pinForgotten);

        controller.forgetPin(u"member-a"_s);
        QVERIFY(controller.pinApprovalActive());
        QCOMPARE(controller.pinApprovalName(), u"Alice"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.deviceFlow().stateName(), u"waiting"_s, 5000);
        controller.cancelPinApproval();
        QVERIFY(!controller.pinApprovalActive());
        QCOMPARE(forgotten.count(), 0);
        QVERIFY(controller.pinStore().hasPin(u"member-a"_s));

        approved = true;
        controller.forgetPin(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(forgotten.count(), 1, 5000);
        QCOMPARE(forgotten.last().at(0).toBool(), false);
        QVERIFY(!controller.pinApprovalActive());
        QVERIFY(controller.pinStore().hasPin(u"member-a"_s));

        account = u"subject-member-a"_s;
        controller.forgetPin(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(forgotten.count(), 2, 5000);
        QCOMPARE(forgotten.last().at(0).toBool(), true);
        QVERIFY(!controller.pinStore().hasPin(u"member-a"_s));

        controller.forgetPin(u"member-a"_s);
        QCOMPARE(forgotten.last().at(0).toBool(), false);
    }

    void anotherServerHasMembersOfItsOwn()
    {
        QTemporaryDir directory;
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}}), other({});
        bool approved = false;
        const auto answer = [&approved](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request, &approved); };
        server.extraHandler = answer;
        other.extraHandler = answer;
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);

        controller.openServerSetup();
        QCOMPARE(controller.route(), u"serverSetup"_s);
        controller.closeServerSetup();
        QCOMPARE(controller.route(), u"shell"_s);
        QCOMPARE(controller.activeMemberId(), u"member-a"_s);

        controller.openServerSetup();
        QVERIFY(controller.saveServerUrl(other.baseUrl().toString()));
        QCOMPARE(controller.route(), u"signIn"_s);
        QCOMPARE(controller.activeMemberId(), QString());
        QTRY_COMPARE_WITH_TIMEOUT(controller.deviceFlow().stateName(), u"waiting"_s, 5000);

        controller.cancelSignIn();
        controller.openServerSetup();
        QVERIFY(controller.saveServerUrl(server.baseUrl().toString()));
        QCOMPARE(controller.route(), u"picker"_s);
        QCOMPARE(controller.pickerEntries().size(), 1);
    }

    void catalogMusicPlaybackAndLyricsUseActiveMemberClient()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QSignalSpy nowPlayingSpy(&controller.playbackQueue(), &PlaybackQueue::nowPlayingRequested);

        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QVERIFY(controller.playbackQueue().startPlaylist(u"playlist-1"_s, u"Road Trip"_s, twoSongs()));
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicEngine().state() == u"playing"_s, 5000);
        QCOMPARE(controller.playbackQueue().currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QVERIFY(nowPlayingSpy.count() >= 1);

        controller.lyricsModel().load(u"song-1"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.lyricsModel().state() == u"ready"_s, 5000);
        QVERIFY(controller.lyricsModel().hasSyncedLyrics());
        controller.lyricsModel().setPosition(2.0);
        QCOMPARE(controller.lyricsModel().currentLine(), 0);
        controller.lyricsModel().setPosition(6.0);
        QCOMPARE(controller.lyricsModel().currentLine(), 1);
    }

    void clearedQueueComesBack()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request); };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
        QVERIFY(controller.playbackQueue().startPlaylist(u"playlist-1"_s, u"Road Trip"_s, twoSongs()));
        QTRY_COMPARE_WITH_TIMEOUT(controller.musicEngine().state(), u"playing"_s, 5000);
        const QVariantList queue = controller.playbackQueue().queue();

        QSignalSpy changes(&controller, &AppController::nowPlayingChanged);
        controller.clearQueue();
        QTRY_VERIFY(!changes.isEmpty());
        QVERIFY(controller.canUndoClearQueue());
        QVERIFY(controller.playbackQueue().queue().isEmpty());
        QVERIFY(!controller.musicPlaying());

        QVERIFY(controller.undoClearQueue());
        QVERIFY(!controller.canUndoClearQueue());
        QCOMPARE(controller.playbackQueue().queue(), queue);
        QTRY_COMPARE_WITH_TIMEOUT(controller.musicEngine().state(), u"playing"_s, 5000);
        QVERIFY(!controller.undoClearQueue());
    }

    void videoPlaybackOpensPlayerAndLeavingStopsIt()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        bool refuses = false;
        server.extraHandler = [&refuses](const LocalHttpServer::Request &request) {
            return refuses && request.path == "/api/stream/delivery" ? jsonResponse(409, {}) : mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        QCOMPARE(controller.movieDetail().value(u"title"_s).toString(), u"Arrival"_s);
        QCOMPARE(controller.movieCredits().size(), 1);

        QSignalSpy opened(&controller, &AppController::playerOpenChanged);
        controller.playMovieVideo(u"video-movie-arrival"_s, 120.0);
        QTRY_VERIFY_WITH_TIMEOUT(controller.playerOpen(), 5000);
        QCOMPARE(controller.playerTitle(), u"Arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.videoEngine().state() == u"playing"_s, 5000);
        QCOMPARE(opened.size(), 1);

        // Another title and an error are no news about the player being open, which would end its full screen.
        refuses = true;
        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.videoError().isEmpty(), 5000);
        QVERIFY(controller.playerOpen());
        QCOMPARE(opened.size(), 1);

        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"idle"_s, 5000);
        QCOMPARE(opened.size(), 2);
    }

    void thePageOfAMovieSaysWhereItWasLeft()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        double reported = 0;
        server.extraHandler = [&reported](const LocalHttpServer::Request &request) {
            if (request.path == "/api/activity/videos/video-movie-arrival/progress") {
                reported = QJsonDocument::fromJson(request.body).object().value(u"positionSeconds"_s).toDouble();
            }
            if (request.path == "/api/movies/movie-arrival") return jsonResponse(200, QJsonObject{{u"data"_s, movieJson(u"movie-arrival"_s, u"Arrival"_s, reported)}});
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        QCOMPARE(controller.movieDetail().value(u"positionText"_s).toString(), QString());

        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        controller.videoEngine().seek(60);
        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        QVERIFY(!controller.movieDetail().isEmpty());
        QTRY_COMPARE_WITH_TIMEOUT(controller.movieDetail().value(u"positionText"_s).toString(), u"1:00"_s, 5000);
    }

    void aFilmHasItsPlaceAndTheEpisodesBesideItOnlyInTvMode()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        const auto episode = [](int number) {
            return QJsonObject{
                {u"publicId"_s, u"episode-%1"_s.arg(number)}, {u"name"_s, u"Part %1"_s.arg(number)},
                {u"seriesPublicId"_s, u"series-1"_s}, {u"seriesName"_s, u"Harbour Watch"_s},
                {u"seasonPublicId"_s, u"season-1"_s}, {u"seasonNumber"_s, 1}, {u"episodeNumber"_s, number},
                {u"videos"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"video-%1"_s.arg(number)}}}},
            };
        };
        /** Whose client asks for the episodes beside a title. */
        QStringList readers;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path == u"/api/tv/series/series-1/episodes"_s) {
                readers.append(QString::fromUtf8(request.headers.value("authorization")).section(u' ', 1));
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{episode(1), episode(2), episode(3)}}});
            }
            if (request.path.startsWith("/api/tv/episodes/episode-") && request.path.count('/') == 4) {
                return jsonResponse(200, QJsonObject{{u"data"_s, episode(QString::fromUtf8(request.path.last(1)).toInt())}});
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        const QVariantMap second{{u"videoId"_s, u"video-2"_s}, {u"titleKind"_s, u"episode"_s}, {u"titleId"_s, u"episode-2"_s}, {u"title"_s, u"Part 2"_s}};

        controller.playViewingItem(second);
        QTRY_VERIFY_WITH_TIMEOUT(controller.playerFacts().value(u"hasNext"_s).toBool(), 5000);
        QCOMPARE(controller.playerFacts(), (QVariantMap{{u"name"_s, u"Part 2"_s}, {u"line"_s, u"Harbour Watch \u00b7 Season 1 \u00b7 Episode 2"_s},
                                                        {u"hasPrevious"_s, true}, {u"hasNext"_s, true}, {u"reading"_s, false}}));
        QCOMPARE(readers, QStringList{u"access-a"_s});

        controller.playEpisodeBeside(1);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().videoId(), u"video-3"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.playerFacts().value(u"name"_s).toString(), u"Part 3"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerFacts().value(u"reading"_s).toBool(), 5000);
        QVERIFY(!controller.playerFacts().value(u"hasNext"_s).toBool());
        // There is nothing after the last one.
        controller.playEpisodeBeside(1);
        controller.playEpisodeBeside(-1);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().videoId(), u"video-2"_s, 5000);

        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        QVERIFY(controller.playerFacts().value(u"name"_s).toString().isEmpty());

        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        controller.setDesktopSession(&api);
        controller.setDesktopMode(true);
        readers.clear();
        controller.playViewingItem(second);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QVERIFY(!controller.playerFacts().value(u"reading"_s).toBool());
        QVERIFY(readers.isEmpty());
    }

    void desktopApiClientDrivesMovieDetailAndPlayback()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);

        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        controller.setDesktopSession(&api);
        controller.setDesktopMode(true);

        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        QCOMPARE(controller.movieDetail().value(u"title"_s).toString(), u"Arrival"_s);
        QCOMPARE(controller.movieCredits().size(), 1);

        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_VERIFY_WITH_TIMEOUT(controller.playerOpen(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
    }

    void mediaAndProgressBelongToTheAccountOfTheMode()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        QStringList deliveryTokens;
        QStringList progressTokens;
        QString lastAction;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            const QString token = QString::fromUtf8(request.headers.value("authorization")).section(u' ', 1);
            if (request.path == "/api/stream/delivery") deliveryTokens.append(token);
            if (request.path == "/api/activity/videos/video-movie-arrival/progress") {
                progressTokens.append(token);
                lastAction = QJsonDocument::fromJson(request.body).object().value(u"action"_s).toString();
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        controller.setDesktopSession(&api);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);

        const QVariantMap movie{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s},
                                {u"videoId"_s, u"video-movie-arrival"_s}, {u"title"_s, u"Arrival"_s}};
        const auto playAndLeave = [&] {
            controller.playViewingItem(movie);
            QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
            controller.videoEngine().seek(60);
            controller.requestLeavePlayer();
            QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        };
        playAndLeave();
        // The seek and the pause are two requests. A pause that is still on its way counts for the member.
        QTRY_COMPARE_WITH_TIMEOUT(lastAction, u"pause"_s, 5000);
        QCOMPARE(QSet<QString>(deliveryTokens.cbegin(), deliveryTokens.cend()), QSet<QString>{u"access-a"_s});
        QCOMPARE(QSet<QString>(progressTokens.cbegin(), progressTokens.cend()), QSet<QString>{u"access-a"_s});

        controller.setDesktopMode(true);
        deliveryTokens.clear();
        progressTokens.clear();
        lastAction.clear();
        playAndLeave();
        QTRY_COMPARE_WITH_TIMEOUT(lastAction, u"pause"_s, 5000);
        QCOMPARE(QSet<QString>(deliveryTokens.cbegin(), deliveryTokens.cend()), QSet<QString>{u"access-desktop"_s});
        QCOMPARE(QSet<QString>(progressTokens.cbegin(), progressTokens.cend()), QSet<QString>{u"access-desktop"_s});
    }

    void thePlayHistoryNamesTheMode()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        QStringList platforms;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/activity/play") {
                platforms.append(QJsonDocument::fromJson(request.body).object().value(u"platform"_s).toString());
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        controller.setDesktopSession(&api);
        const auto playPlaylist = [&] {
            QVERIFY(controller.playbackQueue().startPlaylist(u"playlist-1"_s, u"Road Trip"_s, twoSongs()));
        };
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
        playPlaylist();
        QTRY_COMPARE_WITH_TIMEOUT(platforms, QStringList{u"tv"_s}, 5000);

        controller.setDesktopMode(true);
        playPlaylist();
        QTRY_COMPARE_WITH_TIMEOUT(platforms, (QStringList{u"tv"_s, u"desktop"_s}), 5000);

        controller.setDesktopMode(false);
        playPlaylist();
        QTRY_COMPARE_WITH_TIMEOUT(platforms, (QStringList{u"tv"_s, u"desktop"_s, u"tv"_s}), 5000);
    }

    void leavingThePlayerReportsThePositionToThatAccountOnly()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({});
        bool reachable = true;
        QStringList reports;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/activity/videos/video-movie-arrival/progress") {
                const QString token = QString::fromUtf8(request.headers.value("authorization")).section(u' ', 1);
                reports.append(token + u' ' + QJsonDocument::fromJson(request.body).object().value(u"action"_s).toString());
                if (!reachable) return LocalHttpServer::Response{503, {}, QByteArrayLiteral("{}")};
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient first;
        signIn(first, keys, server);
        controller.setDesktopSession(&first);
        controller.setDesktopMode(true);
        const auto playAndLeave = [&] {
            controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
            QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
            controller.requestLeavePlayer();
        };
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);

        playAndLeave();
        QTRY_COMPARE_WITH_TIMEOUT(reports, QStringList{u"access-desktop pause"_s}, 5000);

        reachable = false;
        reports.clear();
        playAndLeave();
        QTRY_COMPARE_WITH_TIMEOUT(reports, QStringList{u"access-desktop pause"_s}, 5000);
        QCOMPARE(controller.videoEngine().progressReporter()->pendingCount(), 1);

        ApiClient second;
        signIn(second, keys, server, u"second"_s);
        controller.setDesktopSession(&second);
        QCOMPARE(controller.videoEngine().progressReporter()->pendingCount(), 0);
        reachable = true;
        reports.clear();
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        playAndLeave();
        QTRY_COMPARE_WITH_TIMEOUT(reports, QStringList{u"access-second pause"_s}, 5000);
    }

    void aDownloadPlaysSignedOutAndKeepsItsPositionWhenTheAccountChanges()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({});
        QList<QByteArray> paths;
        server.extraHandler = [&paths](const LocalHttpServer::Request &request) {
            paths.append(request.path);
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.setDesktopMode(true);
        QSignalSpy progressed(&controller.videoEngine(), &VideoPlaybackEngine::fileProgressed);
        QVariantMap download{
            {u"downloadId"_s, u"dl_arrival"_s},
            {u"videoPublicId"_s, u"video-movie-arrival"_s},
            {u"titleKind"_s, u"movie"_s},
            {u"titleId"_s, u"movie-arrival"_s},
            {u"title"_s, u"Arrival"_s},
            {u"path"_s, u"/home/member/Videos/Baander/Arrival.mp4"_s},
        };
        controller.playDownload(download);
        QVERIFY(controller.playerOpen());
        QCOMPARE(controller.videoError(), QString());
        QTRY_COMPARE(controller.videoEngine().state(), u"playing"_s);
        QCOMPARE(controller.videoEngine().title(), u"Arrival"_s);
        QVERIFY(controller.videoSession().playsLocalFile());
        controller.videoEngine().seek(60);
        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        QCOMPARE(progressed.size(), 1);
        QCOMPARE(QVariantList(progressed.last()), (QVariantList{u"dl_arrival"_s, 60.0, u"pause"_s}));

        download.insert(u"positionSeconds"_s, 60.0);
        controller.playDownload(download);
        QTRY_COMPARE(controller.videoEngine().state(), u"playing"_s);
        QCOMPARE(controller.videoEngine().position(), 60.0);
        controller.videoEngine().seek(90);
        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        controller.setDesktopSession(&api);
        QVERIFY(!controller.playerOpen());
        QCOMPARE(progressed.size(), 2);
        QCOMPARE(progressed.last().at(1).toDouble(), 90.0);
        QTest::qWait(50);
        for (const QByteArray &path : paths) {
            QVERIFY(!path.startsWith("/api/stream"));
            QVERIFY(!path.endsWith("/progress"));
        }
    }

    void desktopModeAnswersTvSendsAsBusy()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-a"_s)->isRegistered(), 5000);
        controller.setDesktopMode(true);
        server.sendTransferPrepare(u"member-a"_s,
                                   QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}});
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-a"_s, u"prepare"_s, u"rejected"_s, u"destination_busy"_s), 5000);
        QVERIFY(!controller.sendArbitrator().promptOpen());
        QVERIFY(!controller.musicPlaying());
    }

    void aDesktopDiscResumesTheFilmAndOpensItsMenuOnRequest()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({{u"desktop"_s, u"access-desktop"_s}});
        const QString menuId = u"0190a4e2-7c1d-7000-8000-000000000001"_s;
        const auto menuSession = [&](const QString &status, const QJsonValue &title) {
            return QJsonObject{{u"data"_s, QJsonObject{
                {u"id"_s, menuId}, {u"status"_s, status}, {u"revision"_s, title.isNull() ? 1 : 2},
                {u"presentations"_s, QJsonArray{}}, {u"overlay"_s, QJsonValue::Null},
                {u"title"_s, title}, {u"error"_s, QJsonValue::Null},
            }}};
        };
        QJsonObject current = menuSession(u"menu"_s, QJsonValue::Null);
        int menusOpened = 0;
        QList<QJsonObject> progress;
        server.extraHandler = [&](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            if (request.path == "/api/disc-menus") {
                ++menusOpened;
                return jsonResponse(201, current);
            }
            if (request.path == ("/api/disc-menus/"_L1 + menuId).toUtf8()) {
                return request.method == "DELETE" ? noContent() : jsonResponse(200, current);
            }
            if (request.path == "/api/activity/videos/video-extra/progress") {
                progress.append(QJsonDocument::fromJson(request.body).object());
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        FileKeyStore keys(QDir(directory.path()).filePath(u"keys"_s));
        ApiClient api;
        signIn(api, keys, server);
        LiveSocket socket(&api);
        socket.setWebSocketUrl(server.webSocketUrl());
        socket.start();
        QTRY_VERIFY(socket.isConnected() && server.latestSocket(u"desktop"_s) != nullptr);
        QStringList watchedMenus;
        connect(server.latestSocket(u"desktop"_s), &QWebSocket::textMessageReceived, this, [&](const QString &text) {
            const QJsonObject message = QJsonDocument::fromJson(text.toUtf8()).object();
            if (message.value(u"type"_s) == u"disc_menu.watch"_s) watchedMenus.append(message.value(u"sessionId"_s).toString());
        });
        controller.setDesktopSession(&api, {}, &socket);
        controller.setDesktopMode(true);

        QVariantMap movie{
            {u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s},
            {u"videoId"_s, u"video-movie-arrival"_s}, {u"title"_s, u"Arrival"_s},
            {u"positionSeconds"_s, 200.0}, {u"format"_s, u"bluray"_s},
            {u"extras"_s, QVariantList{QVariantMap{{u"videoId"_s, u"video-extra"_s},
                                                   {u"titleId"_s, u"placement-1"_s}}}},
        };
        controller.playViewingItem(movie);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.videoEngine().position(), 200.0);
        QCOMPARE(menusOpened, 0);

        controller.openDiscMenu(movie);
        QTRY_COMPARE_WITH_TIMEOUT(controller.discMenu().state(), u"menu"_s, 5000);
        QCOMPARE(menusOpened, 1);
        QTRY_COMPARE(watchedMenus.value(0), menuId);
        QVERIFY(controller.discMenu().popupSupported());
        QVERIFY(controller.playerOpen());

        // A title of the disc that the film lists as an extra records progress as that extra.
        current = menuSession(u"content"_s, QJsonObject{
            {u"videoPublicId"_s, u"video-extra"_s}, {u"number"_s, 4}, {u"sequence"_s, 1}, {u"chapter"_s, 1},
            {u"startSeconds"_s, 0}, {u"audioStream"_s, QJsonValue::Null}, {u"audioLanguage"_s, QJsonValue::Null},
            {u"subtitleStream"_s, QJsonValue::Null}, {u"subtitleLanguage"_s, QJsonValue::Null}});
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().videoId(), u"video-extra"_s, 10000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        controller.videoEngine().seek(30);

        // Losing the menu leaves the title playing.
        controller.discMenu().failPlayback();
        QVERIFY(controller.discMenu().lostDuringTitle());
        QCOMPARE(controller.videoEngine().state(), u"playing"_s);

        controller.playDiscFeature();
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().videoId(), u"video-movie-arrival"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.videoEngine().position(), 200.0);
        QTRY_VERIFY_WITH_TIMEOUT(!progress.isEmpty(), 5000);
        QCOMPARE(progress.last().value(u"titleKind"_s).toString(), u"extra"_s);
        QCOMPARE(progress.last().value(u"titleId"_s).toString(), u"placement-1"_s);
    }

    void remoteSendUsesAdapterAndAcceptedSwitchStartsPlayback()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QSignalSpy nowPlayingSpy(&controller, &AppController::nowPlayingRequested);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s) != nullptr, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s)->isRegistered()
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);

        const QJsonObject song{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}};
        server.sendTransferPrepare(u"member-b"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QCOMPARE(controller.sendArbitrator().promptSenderName(), u"Bob"_s);
        QCOMPARE(controller.sendArbitrator().promptRemainingSeconds(), 30);
        QVERIFY(controller.sendArbitrator().declinePrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"declined_at_destination"_s), 5000);

        server.sendTransferPrepare(u"member-b"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QVERIFY(controller.sendArbitrator().acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(controller.activeMemberId() == u"member-b"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"start"_s, u"started"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicEngine().state() == u"playing"_s, 5000);
        QCOMPARE(controller.playbackQueue().currentTrack().value(u"publicId"_s).toString(), u"song-remote"_s);
        QVERIFY(nowPlayingSpy.count() >= 1);
    }

    void sendWakeWritesCecMessagesForPromptAndImmediatePlayback()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppOptions options = fixtureOptions(directory.path(), server);
        options.cecPhysicalAddress = u"2.1.0.0"_s;
        baander::input::test::FakeCecDevice *cec = nullptr;
        options.cecDeviceFactory = [&cec] {
            auto device = std::make_unique<baander::input::test::FakeCecDevice>();
            cec = device.get();
            return device;
        };
        AppController controller(options);
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(cec != nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s) != nullptr
                                 && controller.liveSessions().session(u"member-a"_s)->isRegistered()
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);

        const QJsonObject song{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}};
        server.sendTransferPrepare(u"member-b"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QCOMPARE(cec->messages.size(), 2);
        QCOMPARE(cec->messages.at(0).bytes, QByteArray::fromHex("4004"));
        QCOMPARE(cec->messages.at(1).bytes, QByteArray::fromHex("4f822100"));
        QVERIFY(controller.sendArbitrator().declinePrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"declined_at_destination"_s), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(cec->messages.size(), 2, 2000);

        cec->messages.clear();
        server.sendTransferPrepare(u"member-a"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(cec->messages.size() == 2, 5000);
        QCOMPARE(cec->messages.at(0).bytes, QByteArray::fromHex("4004"));
        QCOMPARE(cec->messages.at(1).bytes, QByteArray::fromHex("4f822100"));
    }

    void theSendersPinIsAskedBeforeThePlayerCloses()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-b"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);
        server.sendTransferPrepare(u"member-b"_s, QJsonObject{
            {u"kind"_s, u"video"_s}, {u"publicId"_s, u"video-movie-arrival"_s},
            {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s}}}});
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QVERIFY(controller.sendArbitrator().acceptPrompt());
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.activeMemberId(), u"member-b"_s);

        controller.requestLeavePlayer();
        QVERIFY(controller.railPinPromptOpen());
        QVERIFY(controller.playerOpen());
        QCOMPARE(controller.railPinMemberName(), u"Bob"_s);
        controller.cancelRailPin();
        QVERIFY(!controller.railPinPromptOpen());
        QVERIFY(controller.playerOpen());

        controller.requestLeavePlayer();
        controller.submitRailPin(u"0000"_s);
        QVERIFY(controller.railPinPromptOpen());
        QCOMPARE(controller.railPinErrorMessage(), u"That PIN is incorrect. 4 attempts left."_s);
        QCOMPARE(controller.railPinLockedForSeconds(), 0);
        QVERIFY(controller.playerOpen());
        controller.submitRailPin(u"2468"_s);
        QVERIFY(!controller.railPinPromptOpen());
        QVERIFY(!controller.playerOpen());
    }

    void thePagesOfWhoSentMusicWaitForTheirPin()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            if (request.path != "/api/songs/") return mediaFixtureHandler(request);
            return LocalHttpServer::Response{200, {}, QByteArrayLiteral(R"({"data":[{"publicId":"song-remote","title":"Tiger","length":200}]})")};
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-b"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);
        server.sendTransferPrepare(u"member-b"_s, QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}});
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QVERIFY(controller.sendArbitrator().acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"start"_s, u"started"_s), 5000);
        QCOMPARE(controller.playbackQueue().currentTrack().value(u"title"_s).toString(), u"Tiger"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.railPinPromptOpen(), 5000);
        QCOMPARE(controller.railPinMemberName(), u"Bob"_s);

        controller.submitRailPin(u"2468"_s);
        QVERIFY(!controller.railPinPromptOpen());
        QCOMPARE(controller.activeMemberId(), u"member-b"_s);
        QVERIFY(controller.musicPlaying());
    }

    void aSendThatDoesNotPlayCanGiveTheFilmBack()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-b"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        controller.playMovieVideo(u"video-movie-arrival"_s, 120.0);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);

        server.sendTransferPrepare(u"member-b"_s, QJsonObject{{u"kind"_s, u"podcast"_s}, {u"publicId"_s, u"podcast-1"_s}});
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QVERIFY(controller.sendArbitrator().acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().failureOpen(), 5000);
        QVERIFY(!controller.playerOpen());
        QCOMPARE(controller.sendArbitrator().resumeText(), u"Resume Alice's movie"_s);

        QVERIFY(controller.sendArbitrator().resumePrevious());
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.activeMemberId(), u"member-a"_s);
        QVERIFY(controller.playerOpen());
        QCOMPARE(controller.playerTitle(), u"Arrival"_s);
        QCOMPARE_GE(controller.videoEngine().position(), 120.0);
    }

    void theEndOfTheAppKeepsThePositionOfTheMember()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        QStringList reports;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/activity/videos/video-movie-arrival/progress") {
                const QString token = QString::fromUtf8(request.headers.value("authorization")).section(u' ', 1);
                reports.append(token + u' ' + QJsonDocument::fromJson(request.body).object().value(u"action"_s).toString());
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        controller.shutdown();
        QTRY_VERIFY_WITH_TIMEOUT(controller.shutdownComplete(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(reports, QStringList{u"access-a pause"_s}, 5000);
    }

    void membersWithoutTheTitleAreNamedBeforeItPlays()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            const bool isBob = request.headers.value("authorization").endsWith("access-b");
            if (isBob && request.path == "/api/movies/movie-arrival") return LocalHttpServer::Response{404, {}, QByteArrayLiteral("{}")};
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-b"_s) != nullptr, 5000);
        controller.startWatchTogether({u"member-a"_s, u"member-b"_s}, u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.activeMemberId(), u"member-a"_s, 5000);

        const QString warning = u"Bob cannot see this title in their library and will get no credit."_s;
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.creditWarning(), warning, 5000);
        QCOMPARE(controller.creditExcludedMembers(),
                 (QVariantList{QVariantMap{{u"id"_s, u"member-b"_s}, {u"displayName"_s, u"Bob"_s}}}));
        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.playbackCreditWarning(), warning);

        controller.setDesktopMode(true);
        QCOMPARE(controller.creditWarning(), QString());
        QCOMPARE(controller.creditExcludedMembers(), QVariantList());
    }

    void discMenuPresentationsPlayAdvanceAndStopWithSessionFailure()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        const QString menuId = u"0190a4e2-7c1d-7000-8000-000000000001"_s;
        const QJsonObject session{
            {u"id"_s, menuId},
            {u"status"_s, u"menu"_s},
            {u"revision"_s, 1},
            {u"presentations"_s, QJsonArray{
                QJsonObject{{u"sequence"_s, 1}, {u"mode"_s, u"once"_s}, {u"aspect"_s, u"16:9"_s},
                            {u"width"_s, 1920}, {u"height"_s, 1080}, {u"ready"_s, true},
                            {u"stillSeconds"_s, QJsonValue::Null}},
                QJsonObject{{u"sequence"_s, 2}, {u"mode"_s, u"loop"_s}, {u"aspect"_s, u"16:9"_s},
                            {u"width"_s, 1920}, {u"height"_s, 1080}, {u"ready"_s, true},
                            {u"stillSeconds"_s, QJsonValue::Null}},
            }},
            {u"overlay"_s, QJsonValue::Null},
            {u"title"_s, QJsonValue::Null},
            {u"error"_s, QJsonValue::Null},
        };
        server.extraHandler = [&](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            const QString path = QString::fromUtf8(request.path);
            if (request.method == "GET" && path == u"/api/movies/movie-arrival"_s) {
                LocalHttpServer::Response response = mediaFixtureHandler(request);
                if (response.status == 0) return response;
                QJsonObject root = QJsonDocument::fromJson(response.body).object();
                QJsonObject data = root.value(u"data"_s).toObject();
                QJsonArray videos = data.value(u"videos"_s).toArray();
                if (!videos.isEmpty()) {
                    QJsonObject video = videos.at(0).toObject();
                    QJsonObject source = video.value(u"source"_s).toObject();
                    source.insert(u"menu"_s, true);
                    video.insert(u"source"_s, source);
                    videos[0] = video;
                    data.insert(u"videos"_s, videos);
                    root.insert(u"data"_s, data);
                    response.body = QJsonDocument(root).toJson(QJsonDocument::Compact);
                }
                return response;
            }
            if (path == u"/api/disc-menus"_s && request.method == "POST") {
                return jsonResponse(201, QJsonObject{{u"data"_s, session}});
            }
            if (path == u"/api/disc-menus/"_s + menuId && request.method == "DELETE") {
                return noContent();
            }
            if (path == u"/api/disc-menus/"_s + menuId && request.method == "GET") {
                return jsonResponse(200, QJsonObject{{u"data"_s, session}});
            }
            if (path == u"/api/disc-menus/"_s + menuId + u"/presentations/1"_s && request.method == "GET") {
                return LocalHttpServer::Response{
                    200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("video/mp4")}},
                    QByteArrayLiteral("mp4-one")};
            }
            if (path == u"/api/disc-menus/"_s + menuId + u"/presentations/2"_s && request.method == "GET") {
                return LocalHttpServer::Response{
                    200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("video/mp4")}},
                    QByteArrayLiteral("mp4-two")};
            }
            return mediaFixtureHandler(request);
        };

        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        controller.openMovieDetail(u"movie-arrival"_s);
        QTRY_VERIFY_WITH_TIMEOUT(
            controller.movieDetail().value(u"videos"_s).toList().value(0).toMap()
                .value(u"source"_s).toMap().value(u"menu"_s).toBool(),
            5000);

        controller.playMovieVideo(u"video-movie-arrival"_s, 0.0);
        QTRY_VERIFY_WITH_TIMEOUT(controller.playerOpen(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.videoEngine().presentationActive(), 5000);
        QCOMPARE(controller.videoEngine().presentationSequence(), 1);
        QCOMPARE(controller.videoEngine().presentationLoop(), false);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);

        // The engine's presentation end reaches DiscMenuClient, which starts the next presentation.
        QVERIFY(QMetaObject::invokeMethod(&controller.videoEngine(), "presentationEnded",
                                          Qt::DirectConnection, Q_ARG(int, 1)));
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().presentationSequence(), 2, 5000);
        QCOMPARE(controller.videoEngine().presentationLoop(), true);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);

        // A disc menu failure clears the presentation and stops the engine.
        controller.discMenu().failPlayback();
        QTRY_COMPARE(controller.discMenu().state(), u"failed"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.videoEngine().presentationActive(), 5000);
        QTRY_COMPARE(controller.videoEngine().state(), u"idle"_s);
        QVERIFY(controller.discMenu().overlayVisible());

        controller.requestLeavePlayer();
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
    }

    void membersOfAnotherServerAreNotListed()
    {
        QTemporaryDir directory;
        FakeSessionServer first({{u"alice"_s, u"token-alice"_s}});
        FakeSessionServer second({});
        int withCredentials = 0;
        second.extraHandler = [&withCredentials](const LocalHttpServer::Request &request) {
            withCredentials += request.headers.contains("authorization") ? 1 : 0;
            return mediaFixtureHandler(request);
        };
        seedMember(directory.path(), {u"alice"_s, u"token-alice"_s, u"Alice"_s});
        {
            AppController controller(fixtureOptions(directory.path(), first));
            QCOMPARE(controller.memberStore().count(), 1);
        }
        AppController controller(fixtureOptions(directory.path(), second));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QCOMPARE(controller.memberStore().count(), 0);
        QCOMPARE(controller.route(), u"signIn"_s);

        QVERIFY(controller.saveServerUrl(first.baseUrl().toString()));
        QCOMPARE(controller.memberStore().count(), 1);
        QCOMPARE(controller.route(), u"picker"_s);
        QCOMPARE(withCredentials, 0);
    }

    void anotherMemberSeesNothingOfTheMemberBefore()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            if (request.headers.value("authorization").endsWith("access-b")) return LocalHttpServer::Response{500, {}, "{}"};
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieRows().isEmpty(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movies().isEmpty(), 5000);
        controller.activateMember(u"member-b"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.activeMemberId(), u"member-b"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.moviesLoading(), 5000);
        QCOMPARE(controller.movieRows(), QVariantList());
        QCOMPARE(controller.movies(), QVariantList());
    }

    void aMemberReadsAndHearsBooksByTheNamesOfTheCore()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        QStringList places;
        server.extraHandler = [&places](const LocalHttpServer::Request &request) {
            const bool isAlice = request.headers.value("authorization").endsWith("access-a");
            const auto data = [](const QJsonValue &value) { return jsonResponse(200, QJsonObject{{u"data"_s, value}}); };
            if (request.path == u"/api/libraries"_s) {
                const QString type = isAlice ? u"audiobook"_s : u"podcast"_s;
                return data(QJsonArray{QJsonObject{{u"publicId"_s, u"shelf"_s}, {u"name"_s, u"Shelf"_s}, {u"type"_s, type}}});
            }
            if (request.path == u"/api/spoken-items/book-1"_s) {
                return data(QJsonObject{
                    {u"publicId"_s, u"book-1"_s}, {u"title"_s, u"The Lighthouse Keeper"_s}, {u"byline"_s, u"Ellen Winther"_s}, {u"duration"_s, 7200},
                    {u"files"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"part-1"_s}, {u"start"_s, 0}, {u"duration"_s, 7200}}}},
                    {u"chapters"_s, QJsonArray{}}});
            }
            if (request.path == u"/api/audiobooks/book-1"_s) {
                return data(QJsonObject{
                    {u"publicId"_s, u"book-1"_s}, {u"title"_s, u"The Lighthouse Keeper"_s},
                    {u"listening"_s, QJsonObject{{u"position"_s, QJsonObject{{u"timeMs"_s, 600000}}}, {u"finishedAt"_s, QJsonValue::Null},
                                                 {u"speed"_s, 1.25}, {u"updatedAt"_s, QDateTime::currentDateTimeUtc().toString(Qt::ISODate)}}}});
            }
            if (request.path == u"/api/audiobooks/book-1/position"_s) {
                places.append((isAlice ? u"Alice "_s : u"Bob "_s) + QString::number(QJsonDocument::fromJson(request.body).object().value(u"offsetMs"_s).toInt()));
                return data(QJsonObject{});
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        auto backend = std::make_unique<FakeMusicBackend>();
        FakeMusicBackend *mpv = backend.get();
        controller.musicEngine().setBackend(std::move(backend));
        QCOMPARE(controller.memberClientObject(), nullptr);
        QVERIFY(controller.mediaKinds().isNull());

        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.memberClientObject() != nullptr, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.mediaKinds().toStringList(), (QStringList{u"audiobooks"_s, u"radio"_s}), 5000);
        const QPointer<MemberClient> alice = qobject_cast<MemberClient *>(controller.memberClientObject());
        const auto started = alice->registry().call("spoken.start", {.parameters = baander::client::Json::object({{"item", "book-1"}})},
                                                    [](const baander::client::NamedOutcome &) {});
        QTRY_COMPARE_WITH_TIMEOUT(controller.nowPlaying().value(u"kind"_s).toString(), u"spoken"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.musicEngine().state(), u"playing"_s, 5000);
        QCOMPARE(controller.nowPlaying().value(u"rate"_s).toDouble(), 1.25);
        QCOMPARE(qRound(controller.playingPosition()), 600);
        // What Alice has heard since the last report goes to her place, also when Bob ends her turn.
        mpv->emitPosition(612);
        QVERIFY(places.isEmpty());
        controller.activateMember(u"member-b"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.mediaKinds().toStringList(), (QStringList{u"podcasts"_s, u"radio"_s}), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(alice.isNull(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.nowPlaying().value(u"kind"_s).toString().isEmpty(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(places, QStringList{u"Alice 612000"_s}, 5000);

        controller.setDesktopMode(true);
        QCOMPARE(controller.memberClientObject(), nullptr);
        controller.setDesktopMode(false);
        QVERIFY(controller.memberClientObject() != nullptr);
    }

    void anEpisodeIsFetchedByTheServerBeforeItPlays()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Ghita"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        bool isHere = false;
        QStringList asked;
        server.extraHandler = [&isHere, &asked](const LocalHttpServer::Request &request) {
            const auto data = [](int status, const QJsonValue &value) { return jsonResponse(status, QJsonObject{{u"data"_s, value}}); };
            if (request.path == u"/api/spoken-items/pier"_s) {
                if (!isHere) {
                    return jsonResponse(409, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"The server has to get this episode first."_s}, {u"code"_s, 409},
                                                                                  {u"details"_s, QJsonObject{{u"reason"_s, u"file_awaited"_s}}}}}});
                }
                return data(200, QJsonObject{
                    {u"publicId"_s, u"pier"_s}, {u"title"_s, u"The Old Pier"_s}, {u"byline"_s, u"Harbour Talk"_s}, {u"duration"_s, 3480},
                    {u"files"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"pier"_s}, {u"start"_s, 0}, {u"duration"_s, 3480}}}}, {u"chapters"_s, QJsonArray{}}});
            }
            if (request.path == u"/api/podcasts/episodes/pier"_s) {
                return data(200, QJsonObject{
                    {u"title"_s, u"The Old Pier"_s}, {u"coverUrl"_s, QJsonValue::Null}, {u"show"_s, QJsonObject{{u"publicId"_s, u"talk"_s}, {u"title"_s, u"Harbour Talk"_s}}},
                    {u"listening"_s, QJsonObject{{u"position"_s, QJsonObject{{u"timeMs"_s, 600000}}}, {u"finishedAt"_s, QJsonValue::Null}, {u"speed"_s, 1},
                                                 {u"updatedAt"_s, QDateTime::currentDateTimeUtc().toString(Qt::ISODate)}}}});
            }
            if (request.path == u"/api/podcasts/episodes/pier/file"_s) {
                asked.append(QString::fromLatin1(request.method));
                return data(isHere ? 200 : 202, QJsonObject{{u"state"_s, isHere ? u"kept"_s : u"fetching"_s}, {u"percent"_s, 42}, {u"failure"_s, QJsonValue::Null}});
            }
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.musicEngine().setBackend(std::make_unique<FakeMusicBackend>());
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.memberClientObject() != nullptr, 5000);
        const auto &names = qobject_cast<MemberClient *>(controller.memberClientObject())->registry();
        bool hasBegun = false;
        const auto started = names.call("spoken.start", {.parameters = baander::client::Json::object({{"item", "pier"}})},
                                        [&hasBegun](const baander::client::NamedOutcome &outcome) { hasBegun = outcome.has_value(); });
        QTRY_VERIFY_WITH_TIMEOUT(hasBegun, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.nowPlaying().value(u"title"_s).toString(), u"The Old Pier"_s, 5000);
        QVERIFY(controller.nowPlaying().value(u"preparing"_s).toBool());
        QCOMPARE(controller.nowPlaying().value(u"duration"_s).toDouble(), 0);
        QCOMPARE(asked.constFirst(), u"POST"_s);
        isHere = true;
        QTRY_COMPARE_WITH_TIMEOUT(controller.musicEngine().state(), u"playing"_s, 8000);
        QCOMPARE(qRound(controller.playingPosition()), 600);
        QVERIFY(!controller.nowPlaying().value(u"preparing"_s).toBool());
        QCOMPARE(asked.count(u"POST"_s), 1);
    }

    void theServerAddressIsAnnouncedWhereTheRouteStays()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer first({});
        FakeSessionServer second({});
        for (FakeSessionServer *server : {&first, &second}) {
            server->extraHandler = [](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request); };
        }
        AppOptions options = fixtureOptions(directory.path(), first);
        AppController controller(options);
        QCOMPARE(controller.route(), u"signIn"_s);
        const QMetaObject *type = controller.metaObject();
        QSignalSpy announced(&controller, type->property(type->indexOfProperty("serverBaseUrl")).notifySignal());
        QVERIFY(controller.saveServerUrl(second.baseUrl().toString()));
        QCOMPARE(controller.route(), u"signIn"_s);
        QCOMPARE(controller.serverBaseUrl(), second.baseUrl().toString());
        QVERIFY(!announced.isEmpty());
    }

    void unconfiguredBoxEntersServerUrlWithSetupAndStartsSignIn()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = directory.filePath(u"box.conf"_s);
        QFile file(path);
        QVERIFY(file.open(QIODevice::WriteOnly | QIODevice::Truncate));
        file.write("# box settings\ndevice_name=Living Room TV\nrefresh_rate_matching=off\n");
        file.close();

        FakeSessionServer server({});
        // Nobody approves the box, or its sign-in would be over before the test looks at it.
        bool approved = false;
        server.extraHandler = [&approved](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request, &approved);
        };
        AppOptions options = fixtureOptions(directory.path(), server);
        options.serverBaseUrl = QUrl();
        options.webSocketUrl = QUrl();
        AppController controller(options);
        controller.musicEngine().setLoudnessMeasurer(nullptr);

        QCOMPARE(controller.route(), u"serverSetup"_s);
        QCOMPARE(controller.serverBaseUrl(), QString());
        QVERIFY(controller.boxServerUrl().isEmpty());
        QVERIFY(controller.serverSetupErrorMessage().isEmpty());
        QCOMPARE(controller.deviceFlow().stateName(), u"idle"_s);
        QCOMPARE(controller.boxConfigPath(), path);

        // An invalid address stays on the setup route, keeps the file and reports why.
        QVERIFY(!controller.saveServerUrl(u"ftp://baander.test"_s));
        QCOMPARE(controller.route(), u"serverSetup"_s);
        QVERIFY(controller.serverSetupErrorMessage().contains(u"http"_s, Qt::CaseInsensitive));
        QFile unchanged(path);
        QVERIFY(unchanged.open(QIODevice::ReadOnly));
        const QByteArray before = unchanged.readAll();
        QVERIFY(!before.contains("server_url"));
        unchanged.close();

        QVERIFY(controller.saveServerUrl(u" " + server.baseUrl().toString() + u"/ "_s));
        QVERIFY(controller.serverSetupErrorMessage().isEmpty());
        QCOMPARE(controller.serverBaseUrl(), server.baseUrl().toString());
        QCOMPARE(controller.boxServerUrl(), server.baseUrl().toString());
        QCOMPARE(controller.route(), u"signIn"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.deviceFlow().stateName() == u"waiting"_s, 5000);

        QFile saved(path);
        QVERIFY(saved.open(QIODevice::ReadOnly));
        const QByteArray after = saved.readAll();
        QVERIFY(after.contains("# box settings"));
        QVERIFY(after.contains("device_name=Living Room TV"));
        QVERIFY(after.contains("refresh_rate_matching=off"));
        QVERIFY(after.contains("server_url=" + server.baseUrl().toString().toUtf8()));
        const BoxConfig reloaded = BoxConfig::load(path);
        QVERIFY(reloaded.isValid());
        QCOMPARE(reloaded.serverBaseUrl(), server.baseUrl());
        QVERIFY(!reloaded.refreshRateMatching());
        QCOMPARE(controller.boxRefreshRateMatching(), false);
    }

    void boxSettingsReadConfigAndPersistRefreshRateMatchingLive()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        const QString path = directory.filePath(u"box.conf"_s);
        QFile file(path);
        QVERIFY(file.open(QIODevice::WriteOnly | QIODevice::Truncate));
        file.write(QByteArray("# box settings\nserver_url=") + server.baseUrl().toString().toUtf8()
                   + "\nrefresh_rate_matching=off\n# keep this comment\n");
        file.close();

        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(!controller.boxRefreshRateMatching());
        QVERIFY(!controller.videoEngine().refreshRateMatchingEnabled());
        QVERIFY(controller.boxServerUrl().startsWith(u"http://127.0.0.1"_s));
        QVERIFY(controller.boxKeyStorageSummary().contains(u"Files"_s));
        QCOMPARE(controller.boxConfigPath(), path);

        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QSignalSpy settingsSpy(&controller, &AppController::boxSettingsChanged);
        controller.setBoxRefreshRateMatching(true);
        QVERIFY(controller.boxRefreshRateMatching());
        QVERIFY(controller.videoEngine().refreshRateMatchingEnabled());
        QVERIFY(controller.boxSettingsStatusMessage().isEmpty());
        QVERIFY(settingsSpy.count() >= 1);
        QFile written(path);
        QVERIFY(written.open(QIODevice::ReadOnly));
        const QByteArray text = written.readAll();
        // Windows replaces no file that is open.
        written.close();
        QVERIFY(text.contains("# box settings"));
        QVERIFY(text.contains("# keep this comment"));
        QVERIFY(text.contains("refresh_rate_matching=on"));
        QVERIFY(!text.contains("refresh_rate_matching=off"));
        const BoxConfig reloaded = BoxConfig::load(path);
        QVERIFY(reloaded.isValid());
        QVERIFY(reloaded.refreshRateMatching());

        // The desktop shell has a switch of its own.
        controller.setDesktopRefreshRateMatching(false);
        QVERIFY(controller.boxRefreshRateMatching());
        QVERIFY(!controller.videoEngine().refreshRateMatchingEnabled());
        controller.setDesktopRefreshRateMatching(std::nullopt);
        QVERIFY(controller.videoEngine().refreshRateMatchingEnabled());

        controller.setBoxRefreshRateMatching(false);
        QVERIFY(!controller.boxRefreshRateMatching());
        QVERIFY(!controller.videoEngine().refreshRateMatchingEnabled());
        QFile updated(path);
        QVERIFY(updated.open(QIODevice::ReadOnly));
        QVERIFY(updated.readAll().contains("refresh_rate_matching=off"));
    }

    void boxSettingsSaveFailureLeavesStateAndEngineUnchanged()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString target = directory.filePath(u"real.conf"_s);
        QFile file(target);
        QVERIFY(file.open(QIODevice::WriteOnly | QIODevice::Truncate));
        file.write("server_url=https://baander.app\nrefresh_rate_matching=on\n");
        file.close();
        const QString link = directory.filePath(u"link.conf"_s);
        QVERIFY(baander::tests::makeSymbolicLink(target, link));

        FakeSessionServer server({});
        AppOptions options = fixtureOptions(directory.path(), server);
        options.boxConfigPath = link;
        AppController controller(options);
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QVERIFY(controller.boxRefreshRateMatching());
        QVERIFY(controller.videoEngine().refreshRateMatchingEnabled());
        controller.setBoxRefreshRateMatching(false);
        QVERIFY(controller.boxRefreshRateMatching());
        QVERIFY(controller.videoEngine().refreshRateMatchingEnabled());
        QVERIFY(controller.boxSettingsStatusMessage().contains(u"symbolic link"_s));
        const BoxConfig config = BoxConfig::load(target);
        QVERIFY(config.isValid());
        QVERIFY(config.refreshRateMatching());
    }

    void exitSendsCloseReportsForEveryMember()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        {
            AppController controller(fixtureOptions(directory.path(), server));
            controller.musicEngine().setLoudnessMeasurer(nullptr);
            QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
            QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s)->isRegistered()
                                     && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);
            controller.activateMember(u"member-a"_s);
            server.sendTransferPrepare(u"member-b"_s, QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}});
            QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
            QSignalSpy shutdownSpy(&controller, &AppController::shutdownFinished);
            controller.shutdown();
            QVERIFY(!controller.sendArbitrator().promptOpen());
            QTRY_VERIFY_WITH_TIMEOUT(controller.shutdownComplete(), 5000);
            QTRY_VERIFY_WITH_TIMEOUT(shutdownSpy.count() >= 1, 5000);
        }
        QVERIFY(hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"destination_busy"_s));
        QTRY_VERIFY_WITH_TIMEOUT(server.closeReports.size() == 2, 5000);
        QSet<QString> reportingMembers;
        for (const auto &report : server.closeReports) reportingMembers.insert(report.memberId);
        QVERIFY(reportingMembers.contains(u"member-a"_s));
        QVERIFY(reportingMembers.contains(u"member-b"_s));
    }
};

QTEST_GUILESS_MAIN(AppControllerTest)
#include "tst_app_controller.moc"
