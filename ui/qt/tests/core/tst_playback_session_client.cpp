#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/live_socket.h"
#include "core/playback_authority.h"
#include "core/playback_session_client.h"
#include "core/song_lookup.h"

#include "fake_playback_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonArray>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

using Action = PlaybackIntent::Action;
using Owner = PlaybackAuthority::Owner;

/** A player that obeys at once. `listener*` is what somebody at this device does with it. */
class Engines : public PlaybackAdapter
{
public:
    PlaybackContent held;
    PlaybackObservation state;
    QStringList calls;
    bool refusePrepare = false;
    std::function<void()> changed;

    void listenerPlays(const QStringList &songs, int index, double position = 0)
    {
        held = {FakePlaybackServer::song(songs.at(index)), songs, index, true, true};
        state = {u"playing"_s, position, 1.0};
        changed();
    }

    void listenerSets(const QString &observed)
    {
        state.observedState = observed;
        if (observed == u"stopped"_s) held.loaded = held.busy = false;
        changed();
    }

    void prepare(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        calls.append(u"prepare"_s);
        PlaybackAdapterResult result;
        result.ok = !refusePrepare;
        if (refusePrepare) result.rejectionReason = u"media_unavailable"_s;
        result.observation = state;
        result.observation.position = command.payload.value(u"position"_s).toDouble();
        done(result);
    }

    void quiesce(PlaybackAdapterCallback done) override
    {
        calls.append(u"quiesce"_s);
        state.observedState = u"paused"_s;
        report(done);
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        const QJsonObject &payload = command.payload;
        calls.append(command.type);
        if (command.type == u"start"_s || command.type == u"load"_s) {
            const QStringList queue = payload.value(u"queue"_s).toVariant().toStringList();
            held = {payload.value(u"media"_s).toObject(), queue, payload.value(u"currentTrackIndex"_s).toInt(), true, true};
            state = {payload.value(u"desiredState"_s).toString(), payload.value(u"position"_s).toDouble(), 1.0};
        } else if (command.type == u"play"_s) {
            state.observedState = u"playing"_s;
        } else if (command.type == u"pause"_s) {
            state.observedState = u"paused"_s;
        } else if (command.type == u"seek"_s) {
            state.position = payload.value(u"position"_s).toDouble();
        } else if (command.type == u"stop"_s) {
            stop(done);
            return;
        }
        report(done);
    }

    void stop(PlaybackAdapterCallback done) override
    {
        calls.append(u"stop"_s);
        held.loaded = held.busy = false;
        state.observedState = u"stopped"_s;
        report(done);
    }

    PlaybackObservation observe() override { return state; }
    PlaybackContent content() override { return held; }
    void silenceLostPlayback() override { stop([](const PlaybackAdapterResult &) {}); }

private:
    void report(const PlaybackAdapterCallback &done)
    {
        PlaybackAdapterResult result;
        result.observation = state;
        done(result);
        changed();
    }
};

PlaybackSessionTimings quick()
{
    return {.retryMs = 20, .pollMs = 50, .controlMs = 2000, .transferMs = 5000, .publishMs = 1, .checkpointMs = 0};
}

/** One run of the program on the device whose files are in `directory`. */
struct Program
{
    FileKeyStore keys;
    ApiClient api;
    LiveSocket socket;
    PlaybackAuthority authority;
    SongLookup songs;
    Engines engines;
    std::unique_ptr<PlaybackSessionClient> session;
    QStringList failures;
    QList<QStringList> mirrors;
    QList<PlaybackIntent> played;
    QList<bool> mirrorEnds;

    Program(FakePlaybackServer &server, const QString &directory, const QString &run = u"first"_s,
            const PlaybackSessionTimings &timings = quick())
        : keys(QDir(directory).filePath(u"keys-"_s + run))
        , socket(&api)
    {
        api.setBaseUrl(server.baseUrl());
        api.setDpopKey(keys.create(u"device"_s));
        TokenPair pair;
        pair.accessToken = u"access"_s;
        pair.refreshToken = u"refresh"_s;
        pair.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(pair);
        socket.setWebSocketUrl(server.webSocketUrl());
        socket.setReconnectPolicy(10, 10);
        songs.setApiClient(&api);
        session = std::make_unique<PlaybackSessionClient>(&authority, &engines, &songs, directory, timings);
        engines.changed = [this] { if (session) session->localPlaybackChanged(); };
        QObject::connect(session.get(), &PlaybackSessionClient::failed, &songs,
                         [this](const QString &message) { failures.append(message); });
        QObject::connect(session.get(), &PlaybackSessionClient::mirrorRequested, &songs,
                         [this](const QVariantList &tracks, int index, bool playing) {
            QStringList mirror{QString::number(index), playing ? u"playing"_s : u"paused"_s};
            for (const QVariant &track : tracks) mirror.append(track.toMap().value(u"title"_s).toString());
            mirrors.append(mirror);
        });
        QObject::connect(session.get(), &PlaybackSessionClient::mirrorEnded, &songs,
                         [this](bool keep) { mirrorEnds.append(keep); });
        QObject::connect(session.get(), &PlaybackSessionClient::releaseRequested, &songs,
                         [this] { engines.stop([](const PlaybackAdapterResult &) {}); });
        QObject::connect(session.get(), &PlaybackSessionClient::playRequested, &songs,
                         [this](const PlaybackIntent &intent) { played.append(intent); });
    }

    ~Program() { engines.changed = [] {}; }

    void start()
    {
        socket.start();
        session->attach(&api, u"account"_s, &socket);
    }

    /** Joins and waits until the server knows this device. */
    bool join()
    {
        start();
        return QTest::qWaitFor([this] { return session->isConnected(); });
    }

    QString incarnationOf(const QString &name) const
    {
        for (const QVariant &value : session->destinations()) {
            if (value.toMap().value(u"name"_s).toString() == name) return value.toMap().value(u"incarnationId"_s).toString();
        }
        return {};
    }

    bool offer(Action action, double value = 0) { return authority.offer({.action = action, .value = value}); }
};

QVariantList tracks(const QStringList &ids)
{
    QVariantList result;
    for (const QString &id : ids) result.append(QVariantMap{{u"publicId"_s, id}, {u"title"_s, u"Title "_s + id}});
    return result;
}

} // namespace

class PlaybackSessionClientTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
    }

    void cleanup() { server_.reset(); }

    void playbackHereBecomesTheSessions()
    {
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s, u"b"_s}, 1, 12);

        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(server_->media.toObject(), FakePlaybackServer::song(u"b"_s));
        QCOMPARE(server_->queue, (QJsonArray{u"a"_s, u"b"_s}));
        QCOMPARE(server_->index, 1);
        QCOMPARE(server_->position, 12.0);
        QCOMPARE(server_->desired, u"playing"_s);
        // Publishing states what already happens; the engines were asked nothing.
        QCOMPARE(program.engines.calls, QStringList{});
        QVERIFY(!program.session->isRemote());

        program.engines.listenerSets(u"paused"_s);
        QTRY_COMPARE(server_->desired, u"paused"_s);
        QCOMPARE(program.engines.calls, QStringList{});
        QCOMPARE(program.failures, QStringList{});
    }

    void aLookupThatIsGoneAnswersNobody()
    {
        Program program(*server_, directory_->path());
        auto closed = std::make_unique<SongLookup>();
        closed->setApiClient(&program.api);
        bool answered = false;
        bool answeredLater = false;
        closed->resolve({u"a"_s}, [&answered](bool) { answered = true; });
        program.songs.resolve({u"a"_s}, [&answeredLater](bool) { answeredLater = true; });
        closed.reset();
        QTRY_VERIFY(answeredLater);
        QTest::qWait(50);
        QVERIFY(!answered);
    }

    void stoppedPlaybackHereReleasesTheSession()
    {
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QTRY_VERIFY(server_->clientIsActive() && server_->commands.isEmpty() && !program.session->isBusy());

        program.engines.listenerSets(u"stopped"_s);
        QTRY_VERIFY(server_->active.isEmpty());
        QCOMPARE(server_->media.toObject(), FakePlaybackServer::song(u"a"_s));
    }

    void aTransferStopsPlaybackHereOnlyOnceTheDestinationIsReady()
    {
        Program program(*server_, directory_->path());
        server_->addDevice(u"Kitchen"_s).silent = true;
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s, u"b"_s}, 0, 30);
        QTRY_VERIFY(server_->clientIsActive());

        program.session->transferTo(program.incarnationOf(u"Kitchen"_s));
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"prepare"_s));
        QTRY_COMPARE(program.session->transferState(), u"preparing"_s);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QVERIFY(program.session->isBusy());

        server_->answerFor(u"Kitchen"_s);
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"start"_s));
        QCOMPARE(program.engines.state.observedState, u"paused"_s);
        QCOMPARE(program.engines.calls, QStringList{u"quiesce"_s});

        // Only the destination's own confirmation ends playback here.
        server_->answerFor(u"Kitchen"_s);
        QTRY_VERIFY(program.session->isRemote());
        QTRY_COMPARE(program.engines.state.observedState, u"stopped"_s);
        QCOMPARE(program.session->activeName(), u"Kitchen"_s);
        QCOMPARE(program.authority.owner(), Owner::Remote);
        QTRY_VERIFY(!program.session->isBusy());
        QCOMPARE(program.failures, QStringList{});
    }

    void aRefusedTransferLeavesPlaybackHereAsItWas()
    {
        Program program(*server_, directory_->path());
        server_->addDevice(u"TV"_s, u"tv"_s).silent = true;
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 30);
        QTRY_VERIFY(server_->clientIsActive());

        program.session->transferTo(program.incarnationOf(u"TV"_s));
        QTRY_VERIFY(server_->hasCommandFor(u"TV"_s, u"prepare"_s));
        server_->answerFor(u"TV"_s, false, u"declined_at_destination"_s);

        QTRY_COMPARE(program.failures, QStringList{u"The TV declined."_s});
        QCOMPARE(program.session->message(), u"The TV declined."_s);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QCOMPARE(program.engines.calls, QStringList{});
        QVERIFY(server_->clientIsActive());
    }

    void anUncertainTransferOffersCheckAndPlayHereAnyway()
    {
        Program program(*server_, directory_->path());
        server_->addDevice(u"Kitchen"_s).silent = true;
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 30);
        QTRY_VERIFY(server_->clientIsActive());
        program.session->transferTo(program.incarnationOf(u"Kitchen"_s));
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"prepare"_s));
        server_->answerFor(u"Kitchen"_s);
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"start"_s));
        server_->makeUncertain();

        QTRY_COMPARE(program.session->transferState(), u"uncertain"_s);
        QTRY_COMPARE(program.failures.size(), 1);
        QVERIFY(!program.session->isOverridable());
        // Playing here now could mean two devices playing, so the listener is asked first.
        QVERIFY(program.offer(Action::Play));
        QCOMPARE(program.engines.state.observedState, u"paused"_s);
        QCOMPARE(program.failures.size(), 2);

        program.session->checkDestination();
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"stop"_s));
        server_->makeUncertain();
        server_->setAvailable(u"Kitchen"_s, false);
        QTRY_VERIFY(program.session->isOverridable());
        QVERIFY(program.session->transferTargetGone());

        program.session->playHereAnyway();
        QTRY_VERIFY(server_->clientIsActive());
        // It starts the Play that was refused.
        QTRY_COMPARE(program.engines.calls.last(), u"start"_s);
        QCOMPARE(program.engines.state.position, 30.0);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QCOMPARE(program.authority.owner(), Owner::Local);
        for (const FakePlaybackServer::Request &request : std::as_const(server_->requests)) {
            if (request.path == u"/api/session/override"_s) {
                QCOMPARE(request.capability, server_->client()->capability.toUtf8());
            }
        }
    }

    void aConfirmedStopAtTheDestinationGivesPlaybackBack()
    {
        Program program(*server_, directory_->path());
        server_->addDevice(u"Kitchen"_s).silent = true;
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 30);
        QTRY_VERIFY(server_->clientIsActive());
        program.session->transferTo(program.incarnationOf(u"Kitchen"_s));
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"prepare"_s));
        server_->answerFor(u"Kitchen"_s);
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"start"_s));
        server_->makeUncertain();
        QTRY_COMPARE(program.session->transferState(), u"uncertain"_s);

        program.session->checkDestination();
        QTRY_VERIFY(server_->hasCommandFor(u"Kitchen"_s, u"stop"_s));
        server_->answerFor(u"Kitchen"_s);
        QTRY_COMPARE(program.session->transferState(), QString());
        QCOMPARE(program.authority.owner(), Owner::Local);
        QVERIFY(!program.offer(Action::Play));
    }

    void anotherDevicesPlaybackIsShownAndControlled()
    {
        server_->addDevice(u"Kitchen"_s).volume = 0.4;
        server_->playOn(u"Kitchen"_s, {u"a"_s, u"b"_s, u"c"_s}, 1, 60);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());

        QTRY_COMPARE(program.mirrors.value(0), (QStringList{u"1"_s, u"playing"_s, u"Title a"_s, u"Title b"_s, u"Title c"_s}));
        QVERIFY(program.session->isRemote());
        QVERIFY(program.session->isPlaying());
        QCOMPARE(program.session->remoteKind(), u"song"_s);
        QCOMPARE(program.session->duration(), 200.0);
        QCOMPARE(program.session->volume(), 0.4);
        QTRY_VERIFY(program.session->position() > 60.2);

        QVERIFY(program.offer(Action::Pause));
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QTRY_VERIFY(!program.session->isPlaying());
        QVERIFY(program.offer(Action::Seek, 90));
        QCOMPARE(program.session->position(), 90.0);
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->position, 90.0);
        QVERIFY(program.offer(Action::Volume, 0.7));
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->volume, 0.7);
        QTRY_COMPARE(program.session->volume(), 0.7);

        QVERIFY(program.authority.offer({.action = Action::Next, .tracks = tracks({u"a"_s, u"b"_s, u"c"_s}), .index = 2}));
        QTRY_COMPARE(server_->index, 2);
        QCOMPARE(server_->media.toObject(), FakePlaybackServer::song(u"c"_s));
        QTRY_VERIFY(program.session->isPlaying());
        QTRY_COMPARE(program.mirrors.last().first(), u"2"_s);
        QCOMPARE(server_->actions(), (QStringList{u"pause"_s, u"seek"_s, u"volume"_s, u"load"_s}));
        QCOMPARE(program.engines.calls, QStringList{});
        QCOMPARE(program.failures, QStringList{});
    }

    void goingBackRestartsATrackThatHasPlayed()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s, u"b"_s}, 1, 60, u"paused"_s);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        const PlaybackIntent back{.action = Action::Previous, .tracks = tracks({u"a"_s, u"b"_s}), .index = 0};
        QVERIFY(program.authority.offer(back));
        QTRY_COMPARE(server_->position, 0.0);
        QCOMPARE(server_->index, 1);
        QTRY_VERIFY(!program.session->isBusy());
        QTRY_COMPARE(program.session->position(), 0.0);
        QVERIFY(program.authority.offer(back));
        QTRY_COMPARE(server_->index, 0);
    }

    void aControlFollowsAChangeFromAnotherDevice()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 60);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        bool first = true;
        server_->intercept = [&](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            if (!first || request.path != "/api/session/control") return {.status = 0};
            first = false;
            ++server_->revision;
            return {409, {{"Content-Type", "application/json"}}, R"({"error":{"message":"Playback revision conflict."}})"};
        };
        QVERIFY(program.offer(Action::Pause));
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QCOMPARE(server_->actions(), (QStringList{u"pause"_s, u"pause"_s}));
        QCOMPARE(program.failures, QStringList{});
    }

    void anAnswerThatASnapshotOvertookIsAskedForAgainAtOnce()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 60);
        PlaybackSessionTimings timings = quick();
        timings.pollMs = 60'000;
        Program program(*server_, directory_->path(), u"first"_s, timings);
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        server_->controlDelayMs = 100;
        QVERIFY(program.offer(Action::Pause));
        QTRY_VERIFY(!program.session->isPlaying());
        QVERIFY(program.session->isBusy());
        QTRY_VERIFY(!program.session->isBusy());
        QCOMPARE(server_->actions(), QStringList{u"pause"_s});
        QCOMPARE(program.failures, QStringList{});
    }

    void aRepeatedControlKeepsItsRequestId()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 60);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        int failures = 2;
        server_->intercept = [&](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            return {.status = request.path == "/api/session/control" && failures-- > 0 ? 503 : 0};
        };
        QVERIFY(program.offer(Action::Pause));
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        const QList<QJsonObject> bodies = server_->bodies(u"/api/session/control"_s);
        QVERIFY(bodies.size() >= 3);
        for (const QJsonObject &body : bodies) QCOMPARE(body.value(u"requestId"_s), bodies.first().value(u"requestId"_s));
        QCOMPARE(program.failures, QStringList{});
    }

    void aRefusedChangePutsTheOtherDevicesQueueBack()
    {
        Program program(*server_, directory_->path());
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s, u"b"_s}, 0, 60);
        QVERIFY(program.join());
        QTRY_COMPARE(program.mirrors.size(), 1);

        server_->intercept = [](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            if (request.path != "/api/session/control") return {.status = 0};
            return {422, {{"Content-Type", "application/json"}}, R"({"error":{"message":"The queue is too long."}})"};
        };
        QVERIFY(program.authority.offer({.action = Action::Queue, .tracks = tracks({u"a"_s, u"x"_s}), .index = 0}));
        QTRY_COMPARE(program.failures, QStringList{u"The queue is too long."_s});
        QTRY_COMPARE(program.mirrors.size(), 2);
        QCOMPARE(program.mirrors.last(), program.mirrors.first());
    }

    void anIncomingTransferStartsTheEnginesAtItsQueueAndPosition()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s, u"b"_s, u"c"_s}, 2, 95);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        server_->beginTransfer(server_->client()->incarnationId);
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(program.engines.calls, (QStringList{u"prepare"_s, u"start"_s}));
        QCOMPARE(program.engines.held.queue, (QStringList{u"a"_s, u"b"_s, u"c"_s}));
        QCOMPARE(program.engines.held.index, 2);
        QCOMPARE(program.engines.state.position, 95.0);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QTRY_VERIFY(!program.session->isRemote());
        QCOMPARE(program.authority.owner(), Owner::Local);
        // The queue that came along is this device's own now.
        QCOMPARE(program.mirrorEnds, QList<bool>{true});
        // Nothing was sent back about playback the session itself started here.
        QTest::qWait(50);
        QCOMPARE(server_->actions(), QStringList{});
    }

    void playbackComesBackFromAnotherDevice()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        program.session->playHere();
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(program.engines.state.position, 40.0);
        QCOMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QTRY_VERIFY(!program.session->isBusy());
        QCOMPARE(program.failures, QStringList{});
    }

    void playbackThatEndsElsewhereGivesThisDevicesQueueBack()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        server_->active.clear();
        ++server_->revision;
        server_->setAvailable(u"Kitchen"_s, true);
        QTRY_VERIFY(!program.session->isRemote());
        QCOMPARE(program.mirrorEnds, QList<bool>{false});
        QCOMPARE(program.authority.owner(), Owner::Local);
        QVERIFY(program.session->isResumable());
    }

    void anotherDeviceTakingTheSessionSilencesPlaybackHere()
    {
        server_->addDevice(u"Kitchen"_s);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        QTRY_COMPARE(server_->desired, u"playing"_s);

        server_->playOn(u"Kitchen"_s, {u"z"_s}, 0, 0);
        QTRY_COMPARE(program.engines.state.observedState, u"stopped"_s);
        QTRY_VERIFY(program.session->isRemote());
    }

    void playbackStartedWithoutTheServerStaysHere()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"z"_s}, 0, 0);
        Program program(*server_, directory_->path());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QVERIFY(program.join());

        QTest::qWait(50);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QVERIFY(!program.session->isRemote());
        QCOMPARE(program.authority.owner(), Owner::Local);
        QCOMPARE(server_->device(u"Kitchen"_s)->observed, u"playing"_s);
    }

    void aLoadRefusedForALostDeviceStartsOnceTheListenerOverridesIt()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"z"_s}, 0, 0);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());
        server_->setAvailable(u"Kitchen"_s, false);
        QTRY_VERIFY(program.session->isUnconfirmed());
        QVERIFY(program.session->isOverridable());
        QVERIFY(!program.session->isPlaying());

        QVERIFY(program.authority.offer({.action = Action::Load, .media = FakePlaybackServer::song(u"a"_s),
                                         .tracks = tracks({u"a"_s}), .index = 0}));
        QCOMPARE(program.failures.size(), 1);
        program.session->playHereAnyway();
        QTRY_COMPARE(program.played.size(), 1);
        QCOMPARE(program.played.first().media, FakePlaybackServer::song(u"a"_s));
        QVERIFY(server_->active.isEmpty());
    }

    void anOverrideWithoutARefusedRequestStartsNothing()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"z"_s}, 0, 20);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        server_->setAvailable(u"Kitchen"_s, false);
        QTRY_VERIFY(program.session->isOverridable());

        program.session->playHereAnyway();
        QTRY_VERIFY(server_->active.isEmpty());
        QTRY_VERIFY(!program.session->isBusy() && !program.session->isRemote());
        QTest::qWait(50);
        QVERIFY(server_->active.isEmpty());
        QCOMPARE(program.engines.calls, QStringList{});
        QVERIFY(program.session->isResumable());
    }

    void aLostConnectionKeepsRemotePlaybackAndRefusesControls()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());

        program.socket.stop();
        program.session->handleSessionEnded();
        QVERIFY(!program.session->isConnected());
        QVERIFY(program.session->isRemote());
        QVERIFY(program.offer(Action::Pause));
        QCOMPARE(program.failures, QStringList{u"Connection lost. Remote playback may still be active."_s});
        QCOMPARE(server_->actions(), QStringList{});
    }

    void aReconnectKeepsPlaybackHere()
    {
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        const QString before = server_->active;

        server_->dropSockets();
        QTRY_VERIFY(!server_->active.isEmpty() && server_->active != before);
        QTRY_VERIFY(program.session->isConnected());
        QVERIFY(server_->clientIsActive());
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QCOMPARE(program.engines.calls, QStringList{});
    }

    void leavingReportsWherePlaybackHereWas()
    {
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        program.engines.state.position = 33;

        bool reported = false;
        program.session->leave([&] { reported = true; });
        QTRY_VERIFY(reported);
        QVERIFY(server_->active.isEmpty());
        QCOMPARE(server_->position, 33.0);
        QVERIFY(!program.session->isConnected());
        QCOMPARE(program.authority.owner(), Owner::Local);

        // A clean end leaves nothing to recover.
        Program next(*server_, directory_->path(), u"second"_s);
        QVERIFY(next.join());
        QVERIFY(server_->bodies(u"/api/session/recover-local"_s).isEmpty());
    }

    void aRestartBringsAnInterruptedSongBackPaused()
    {
        {
            Program program(*server_, directory_->path());
            QVERIFY(program.join());
            program.engines.listenerPlays({u"a"_s, u"b"_s}, 1, 5);
            QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
            program.engines.state.position = 71;
            program.session->localPositionChanged();
        }
        server_->lapseClient();

        Program program(*server_, directory_->path(), u"second"_s);
        QVERIFY(program.join());
        const QList<QJsonObject> bodies = server_->bodies(u"/api/session/recover-local"_s);
        QCOMPARE(bodies.size(), 1);
        QCOMPARE(bodies.first().value(u"checkpoint"_s).toObject().value(u"position"_s).toDouble(), 71.0);
        // The earlier playback is settled before this run registers as its successor.
        QVERIFY(server_->log.lastIndexOf(u"register"_s) > server_->log.indexOf(u"recover"_s));
        QTRY_VERIFY(server_->clientIsActive());
        QCOMPARE(program.engines.held.queue, (QStringList{u"a"_s, u"b"_s}));
        QCOMPARE(program.engines.held.index, 1);
        QCOMPARE(program.engines.state.position, 71.0);
        QCOMPARE(program.engines.state.observedState, u"paused"_s);
        QCOMPARE(program.failures, QStringList{});
    }

    void aRefusedRecoverySaysThatPlaybackIsUnconfirmed()
    {
        {
            Program program(*server_, directory_->path());
            QVERIFY(program.join());
            program.engines.listenerPlays({u"a"_s}, 0, 5);
            QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        }
        // Another device has taken the session since and is gone too.
        server_->lapseClient();
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"z"_s}, 0, 0);
        server_->setAvailable(u"Kitchen"_s, false);
        server_->intercept = [](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            if (request.path != "/api/session/recover-local") return {.status = 0};
            return {409, {{"Content-Type", "application/json"}}, R"({"error":{"message":"Recovery refused."}})"};
        };

        Program program(*server_, directory_->path(), u"second"_s);
        QVERIFY(program.join());
        QTRY_COMPARE(program.session->recoveryMessage(),
                     u"The server refused the recovery of previous playback. It remains unconfirmed."_s);
        QCOMPARE(program.engines.calls, QStringList{});
        QVERIFY(!program.session->isRecoveryRetryable());
    }

    void anUnansweredRecoveryCanBeTriedAgain()
    {
        {
            Program program(*server_, directory_->path());
            QVERIFY(program.join());
            program.engines.listenerPlays({u"a"_s}, 0, 5);
            QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        }
        server_->lapseClient();
        bool down = true;
        server_->intercept = [&](const LocalHttpServer::Request &request) -> LocalHttpServer::Response {
            return {.status = down && request.path == "/api/session/recover-local" ? 503 : 0};
        };

        Program program(*server_, directory_->path(), u"second"_s);
        QVERIFY(program.join());
        QVERIFY(program.session->isRecoveryRetryable());
        QCOMPARE(program.session->recoveryMessage(),
                 u"The server did not answer the check of previous local playback."_s);
        down = false;
        program.session->retryRecovery();
        QTRY_VERIFY(!program.session->isRecoveryRetryable());
        QTRY_VERIFY(!program.session->recoveryMessage().startsWith(u"Checking"_s));
    }

    void aSecondProgramIsADestinationOfItsOwn()
    {
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 5);
        QTRY_VERIFY(server_->clientIsActive() && !program.session->isBusy());
        const QString playing = server_->active;

        Program second(*server_, directory_->path(), u"second"_s);
        QVERIFY(second.join());
        QTRY_VERIFY(second.session->isRemote());
        QCOMPARE(server_->active, playing);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QVERIFY(server_->bodies(u"/api/session/recover-local"_s).isEmpty());
    }

    void aPartyKeepsTheSessionFromTheEngines()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_VERIFY(program.session->isRemote());
        QList<Action> led;
        program.authority.take(Owner::Party, [&](const PlaybackIntent &intent) {
            led.append(intent.action);
            return true;
        });
        QVERIFY(program.offer(Action::Pause));
        QCOMPARE(led, QList<Action>{Action::Pause});

        server_->beginTransfer(server_->client()->incarnationId);
        QTRY_VERIFY(server_->transfer.isEmpty());
        QVERIFY(!server_->clientIsActive());
        QCOMPARE(program.engines.calls, QStringList{});
        // The other device still plays, so it owns playback again once the party is over.
        program.authority.release(Owner::Party);
        QCOMPARE(program.authority.owner(), Owner::Remote);
    }

    void whatAPartyPlaysIsNotTheSessions()
    {
        server_->addDevice(u"Kitchen"_s);
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        program.engines.listenerPlays({u"a"_s}, 0, 20);
        QTRY_VERIFY(server_->clientIsActive());
        QSignalSpy releases(program.session.get(), &PlaybackSessionClient::releaseRequested);
        program.authority.take(Owner::Party, [](const PlaybackIntent &) { return true; });
        QTRY_VERIFY(!server_->clientIsActive());
        // The party's song happens to be the one the session holds.
        program.engines.listenerPlays({u"a"_s}, 0, 90);
        program.session->localPositionChanged();
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        QTRY_VERIFY(program.session->isRemote());
        QCOMPARE(releases.size(), 0);
        QCOMPARE(program.engines.state.observedState, u"playing"_s);
        QCOMPARE(program.authority.owner(), Owner::Party);
    }

    void anIntentGoesOnToWhoeverDealsWithIt()
    {
        PlaybackAuthority authority;
        QStringList asked;
        const auto handler = [&asked](const QString &name, Action dealsWith) {
            return [&asked, name, dealsWith](const PlaybackIntent &intent) {
                asked.append(name);
                return intent.action == dealsWith;
            };
        };
        authority.take(Owner::Remote, handler(u"remote"_s, Action::Queue));
        authority.take(Owner::Party, handler(u"party"_s, Action::Pause));
        authority.watch(handler(u"watcher"_s, Action::Load));
        QVERIFY(authority.offer({.action = Action::Load}));
        QVERIFY(authority.offer({.action = Action::Pause}));
        QVERIFY(authority.offer({.action = Action::Queue}));
        QVERIFY(!authority.offer({.action = Action::Seek}));
        QCOMPARE(asked, (QStringList{u"watcher"_s, u"watcher"_s, u"party"_s, u"watcher"_s, u"party"_s, u"remote"_s,
                                     u"watcher"_s, u"party"_s, u"remote"_s}));
        const PlaybackAuthority::Driver driver(&authority);
        QVERIFY(!authority.offer({.action = Action::Load}));
    }

    void aRemoteVideoIsNamed()
    {
        server_->addDevice(u"TV"_s, u"tv"_s);
        server_->playOn(u"TV"_s, {u"video-1"_s}, 0, 600);
        server_->queue = {};
        server_->media = QJsonObject{{u"kind"_s, u"video"_s}, {u"publicId"_s, u"video-1"_s},
                                     {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-1"_s}}}};
        ++server_->revision;
        Program program(*server_, directory_->path());
        QVERIFY(program.join());
        QTRY_COMPARE(program.session->videoTitle(), u"Arrival"_s);
        QCOMPARE(program.session->duration(), 6960.0);
        QCOMPARE(program.session->remoteKind(), u"video"_s);
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
};

QTEST_GUILESS_MAIN(PlaybackSessionClientTest)
#include "tst_playback_session_client.moc"
