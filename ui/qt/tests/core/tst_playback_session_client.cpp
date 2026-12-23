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
#include <QTemporaryDir>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace std::chrono_literals;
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
    return {.retry = 20ms, .poll = 50ms, .control = 2s, .transfer = 5s, .publish = 1ms, .checkpoint = 0ms};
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

    Program(FakePlaybackServer &server, const QString &directory, const QString &run = u"first"_s)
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
        session = std::make_unique<PlaybackSessionClient>(&authority, &engines, &songs, directory, quick());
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

    void theSessionEndsWithTheObjectsItWasGiven()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"a"_s}, 0, 40);
        Program program(*server_, directory_->path());
        auto socket = std::make_unique<LiveSocket>(&program.api);
        socket->setWebSocketUrl(server_->webSocketUrl());
        socket->start();
        program.session->attach(&program.api, u"account"_s, socket.get());
        QTRY_VERIFY(program.session->isRemote());

        socket.reset();
        QVERIFY(!program.session->isConnected());
        QVERIFY(!program.session->isRemote());
        QCOMPARE(program.authority.owner(), Owner::Local);
        QCOMPARE(program.failures, QStringList{});
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
};

QTEST_GUILESS_MAIN(PlaybackSessionClientTest)
#include "tst_playback_session_client.moc"
