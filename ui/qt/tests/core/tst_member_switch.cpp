#include "core/active_member.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/member_picker_model.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/playback_adapter.h"
#include "core/tpm_key_store.h"

#include "fake_session_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QVariantMap>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

struct Fixture
{
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore store;
    PinStore pins;

    Fixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
        , pins(QDir(directory.path()).filePath(u"pins"_s))
    {
    }

    Member addMember(const QString &id, const QString &avatar = {})
    {
        const QString keyId = u"key-"_s + id;
        const auto key = fileStore.create(keyId);
        if (key == nullptr) qFatal("Could not create a test key.");
        Member member;
        member.id = id;
        member.subject = u"subject-"_s + id;
        member.displayName = id;
        member.avatar = avatar;
        member.keyId = keyId;
        member.keyBackend = KeyBackend::File;
        if (!store.add(member)) qFatal("Could not add a test member.");
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + id;
        tokens.refreshToken = u"refresh-"_s + id;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        if (!store.saveTokens(id, tokens)) qFatal("Could not save test member tokens.");
        return member;
    }

    QHash<QString, QString> tokens(const QStringList &ids) const
    {
        QHash<QString, QString> result;
        for (const QString &id : ids) result.insert(id, u"access-"_s + id);
        return result;
    }
};

class TestAdapter : public PlaybackAdapter
{
public:
    PlaybackObservation observation;
    int stopCalls = 0;

    void prepare(const PlaybackCommand &, PlaybackAdapterCallback done) override
    {
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation = observation;
        done(result);
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        PlaybackAdapterResult result;
        result.observation = observation;
        if (command.type == QStringLiteral("stop")) {
            result.observation.observedState = QStringLiteral("stopped");
            observation = result.observation;
        }
        done(result);
    }

    void stop(PlaybackAdapterCallback done) override
    {
        ++stopCalls;
        PlaybackAdapterResult result;
        result.observation = observation;
        result.observation.observedState = QStringLiteral("stopped");
        observation = result.observation;
        done(result);
    }

    PlaybackObservation observe() override { return observation; }
};

QJsonObject song(const QString &id)
{
    return QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, id}};
}

} // namespace

class MemberSwitchTest : public QObject
{
    Q_OBJECT

private slots:
    void switchingStopsPreviousPlaybackAndReleasesSession()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        fixture.addMember(u"member-b"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));

        MemberLiveSessions sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                                    u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();
        QTRY_VERIFY_WITH_TIMEOUT(sessions.session(u"member-a"_s) != nullptr
                                 && sessions.session(u"member-b"_s) != nullptr, 5000);
        MemberLiveSession *boxA = sessions.session(u"member-a"_s);
        MemberLiveSession *boxB = sessions.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);

        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 42.5, std::nullopt};
        boxA->setAdapter(&adapterA);
        server.setPlaying(u"member-a"_s, song(u"song00000000000000001"_s), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                                 == boxA->endpoint()->endpoint().incarnationId, 5000);

        FakeSessionServer::Registration aFirst;
        int aRegistrations = 0;
        for (const auto &registration : server.registrations) {
            if (registration.memberId == u"member-a"_s) {
                aFirst = registration;
                ++aRegistrations;
            }
        }
        QCOMPARE(aRegistrations, 1);
        const QString aOldIncarnation = boxA->endpoint()->endpoint().incarnationId;
        const QString bIncarnation = boxB->endpoint()->endpoint().incarnationId;

        ActiveMember active(fixture.store, &sessions);
        QSignalSpy activeSpy(&active, &ActiveMember::activeMemberChanged);
        bool switchDone = false;
        bool switchOk = false;
        QString switchError;
        active.switchTo(u"member-a"_s, [&](bool ok, const QString &error) {
            switchDone = true;
            switchOk = ok;
            switchError = error;
        });
        QVERIFY(switchDone);
        QVERIFY2(switchOk, qPrintable(switchError));
        QCOMPARE(active.memberId(), u"member-a"_s);
        QCOMPARE(activeSpy.count(), 1);

        switchDone = false;
        switchOk = false;
        switchError.clear();
        active.switchTo(u"member-b"_s, [&](bool ok, const QString &error) {
            switchDone = true;
            switchOk = ok;
            switchError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(switchDone, 5000);
        QVERIFY2(switchOk, qPrintable(switchError));
        QCOMPARE(active.memberId(), u"member-b"_s);
        QCOMPARE(active.displayName(), u"member-b"_s);
        QCOMPARE(activeSpy.count(), 2);

        QCOMPARE(server.controls.size(), 1);
        QCOMPARE(server.controls.first().memberId, u"member-a"_s);
        QCOMPARE(server.controls.first().action, u"stop"_s);
        QCOMPARE(server.acks.size(), 1);
        QCOMPARE(server.acks.first().type, u"stop"_s);
        QCOMPARE(server.acks.first().ack.value(u"outcome"_s).toString(), u"stopped"_s);
        QCOMPARE(server.closeReports.size(), 1);
        QCOMPARE(server.closeReports.first().memberId, u"member-a"_s);
        QCOMPARE(server.closeReports.first().body.value(u"incarnationId"_s).toString(), aOldIncarnation);

        const FakeSessionServer::Registration aFresh = server.registrations.last();
        QCOMPARE(aFresh.memberId, u"member-a"_s);
        QCOMPARE(aFresh.endpointId, aFirst.endpointId);
        QCOMPARE(aFresh.pageId, aFirst.pageId);
        QCOMPARE(aFresh.epoch, aFirst.epoch + 1);
        QVERIFY(aFresh.incarnationId != aFirst.incarnationId);
        QVERIFY(server.acks.first().seq < server.closeReports.first().seq);
        QVERIFY(server.closeReports.first().seq < aFresh.seq);

        const auto &stateA = server.member(u"member-a"_s);
        QVERIFY(stateA.activeIncarnationId.isEmpty());
        QCOMPARE(stateA.desiredState, u"paused"_s);
        QCOMPARE(stateA.observedState, u"paused"_s);
        for (const auto &endpoint : stateA.endpoints) {
            QVERIFY(endpoint.observedState != u"playing"_s);
        }
        QCOMPARE(adapterA.observation.observedState, u"stopped"_s);
        QVERIFY(adapterA.stopCalls >= 1);
        QVERIFY(boxB->isRegistered());
        QCOMPARE(boxB->endpoint()->endpoint().incarnationId, bIncarnation);
        for (const auto &report : server.closeReports) {
            QVERIFY(report.memberId != u"member-b"_s);
        }

        bool shutdownDone = false;
        sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
        QTRY_VERIFY_WITH_TIMEOUT(shutdownDone, 5000);
    }

    void approvalAgainMemberIsNotSwitched()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        const Member b = fixture.addMember(u"member-b"_s);
        QVERIFY(fixture.store.setNeedsApproval(b.id, true));

        ActiveMember active(fixture.store);
        active.switchTo(u"member-a"_s);
        QCOMPARE(active.memberId(), u"member-a"_s);
        bool done = false;
        bool ok = true;
        QString error;
        active.switchTo(b.id, [&](bool resultOk, const QString &resultError) {
            done = true;
            ok = resultOk;
            error = resultError;
        });
        QVERIFY(done);
        QVERIFY(!ok);
        QVERIFY(error.contains(u"approve"_s, Qt::CaseInsensitive));
        QCOMPARE(active.memberId(), u"member-a"_s);
    }

    void pickerModelShowsAvatarsMarksPinsAndActiveMember()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"gradient-violet"_s);
        const Member b = fixture.addMember(u"member-b"_s, u"https://baander.app/avatar.png"_s);
        fixture.addMember(u"member-c"_s, u"gradient-teal"_s);
        QVERIFY(fixture.store.setNeedsApproval(b.id, true));
        QVERIFY(fixture.pins.setPin(u"member-c"_s, u"2468"_s).ok());

        ActiveMember active(fixture.store);
        active.switchTo(u"member-a"_s);
        QCOMPARE(active.memberId(), u"member-a"_s);
        MemberPickerModel model(fixture.store, fixture.pins, &active);
        QSignalSpy changedSpy(&model, &MemberPickerModel::entriesChanged);

        const QVariantList entries = model.entries();
        QCOMPARE(entries.size(), 3);
        const QVariantMap a = entries.at(0).toMap();
        QCOMPARE(a.value(u"id"_s).toString(), u"member-a"_s);
        QCOMPARE(a.value(u"displayName"_s).toString(), u"member-a"_s);
        QCOMPARE(a.value(u"avatar"_s).toString(), u"gradient-violet"_s);
        QVERIFY(!a.value(u"needsApproval"_s).toBool());
        QVERIFY(!a.value(u"hasPin"_s).toBool());
        QVERIFY(a.value(u"isActive"_s).toBool());

        const QVariantMap bMap = entries.at(1).toMap();
        QCOMPARE(bMap.value(u"avatar"_s).toString(), u"https://baander.app/avatar.png"_s);
        QVERIFY(bMap.value(u"needsApproval"_s).toBool());
        QVERIFY(!bMap.value(u"isActive"_s).toBool());

        const QVariantMap cMap = entries.at(2).toMap();
        QVERIFY(cMap.value(u"hasPin"_s).toBool());
        QCOMPARE(cMap.value(u"lockedForSeconds"_s).toInt(), 0);

        QCOMPARE(model.actionFor(u"member-a"_s), MemberPickerModel::PickAction::Select);
        QCOMPARE(model.actionFor(u"member-b"_s), MemberPickerModel::PickAction::ApproveAgain);
        QCOMPARE(model.actionFor(u"member-c"_s), MemberPickerModel::PickAction::AskPin);
        QCOMPARE(model.actionFor(u"missing"_s), MemberPickerModel::PickAction::Missing);

        active.switchTo(u"member-c"_s);
        QCOMPARE(active.memberId(), u"member-c"_s);
        QVERIFY(changedSpy.count() >= 1);
        const QVariantList updated = model.entries();
        QVERIFY(!updated.at(0).toMap().value(u"isActive"_s).toBool());
        QVERIFY(updated.at(2).toMap().value(u"isActive"_s).toBool());
        const int changesBeforePin = changedSpy.count();
        QVERIFY(fixture.pins.setPin(u"member-a"_s, u"1357"_s).ok());
        QVERIFY(changedSpy.count() > changesBeforePin);
        QVERIFY(model.entries().at(0).toMap().value(u"hasPin"_s).toBool());
    }
};

QTEST_GUILESS_MAIN(MemberSwitchTest)
#include "tst_member_switch.moc"
