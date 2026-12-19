#include "core/api_client.h"
#include "core/box_config.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_manager.h"
#include "core/member_settings_model.h"
#include "core/member_store.h"
#include "core/pin_service.h"
#include "core/pin_store.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QCryptographicHash>
#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <sys/stat.h>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

QJsonObject deviceAuthorization()
{
    return QJsonObject{
        {u"device_code"_s, u"device-code-1"_s},
        {u"user_code"_s, u"REAP-PROV"_s},
        {u"verification_uri"_s, u"https://baander.app/device"_s},
        {u"verification_uri_complete"_s, u"https://baander.app/device?user_code=REAP-PROV"_s},
        {u"expires_in"_s, 900},
        {u"interval"_s, 1},
    };
}

QJsonObject tokenResponse(const QString &access, const QString &refresh)
{
    return QJsonObject{
        {u"access_token"_s, access},
        {u"token_type"_s, u"DPoP"_s},
        {u"expires_in"_s, 3600},
        {u"refresh_token"_s, refresh},
        {u"scope"_s, u"profile library playlist preferences live"_s},
    };
}

QJsonObject profile(const QString &subject, const QString &name)
{
    return QJsonObject{
        {u"data"_s, QJsonObject{{u"publicId"_s, subject}, {u"name"_s, name}}},
    };
}

struct Fixture
{
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore store;
    PinStore pins;

    explicit Fixture(TpmProbeResult tpm = TpmProbeResult::missing())
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [tpm] { return tpm; })
        , store(QDir(directory.path()).filePath(u"members"_s))
        , pins(QDir(directory.path()).filePath(u"pins"_s))
    {
    }

    Member addMember(const QString &id, const QString &subject, const QString &name)
    {
        const QString keyId = u"key-"_s + id;
        const auto key = fileStore.create(keyId);
        Q_ASSERT(key != nullptr);
        Member member;
        member.id = id;
        member.subject = subject;
        member.displayName = name;
        member.avatar = u"gradient-violet"_s;
        member.keyId = keyId;
        member.keyBackend = KeyBackend::File;
        const bool added = store.add(member);
        Q_ASSERT(added);
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + id;
        tokens.refreshToken = u"refresh-"_s + id;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        const bool saved = store.saveTokens(id, tokens);
        Q_ASSERT(saved);
        return member;
    }
};

} // namespace

class MemberPinTest : public QObject
{
    Q_OBJECT

private slots:
    void pinIsStoredAsPrivateArgon2idHashAndVerifies()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());

        const PinStore::Result set = fixture.pins.setPin(u"member-a"_s, u"2468"_s);
        QVERIFY2(set.ok(), qPrintable(set.error));
        QVERIFY(fixture.pins.hasPin(u"member-a"_s));

        const QString path = fixture.pins.pinFilePath(u"member-a"_s);
        struct stat pinStat {};
        QCOMPARE(::stat(QFile::encodeName(path).constData(), &pinStat), 0);
        QCOMPARE(pinStat.st_mode & 07777, 0600);

        QFile file(path);
        QVERIFY(file.open(QIODevice::ReadOnly));
        const QByteArray contents = file.readAll();
        QVERIFY(!contents.contains("2468"));
        const QJsonObject json = QJsonDocument::fromJson(contents).object();
        QCOMPARE(json.value(u"version"_s).toInt(), 1);
        const QByteArray salt = QByteArray::fromBase64(json.value(u"salt"_s).toString().toLatin1());
        const QByteArray hash = QByteArray::fromBase64(json.value(u"hash"_s).toString().toLatin1());
        QCOMPARE(salt.size(), PinStore::kSaltBytes);
        QCOMPARE(hash.size(), PinStore::kHashBytes);
        QCOMPARE(json.value(u"memoryKiB"_s).toInt(), int(PinStore::kMemoryKiB));
        QCOMPARE(json.value(u"iterations"_s).toInt(), int(PinStore::kIterations));
        QCOMPARE(json.value(u"lanes"_s).toInt(), int(PinStore::kLanes));

        PinStore::Result checked = fixture.pins.verifyPin(u"member-a"_s, u"2468"_s);
        QVERIFY(checked.ok());
        checked = fixture.pins.verifyPin(u"member-a"_s, u"0000"_s);
        QCOMPARE(checked.status, PinStore::Status::Wrong);
        QCOMPARE(checked.remainingAttempts, 4);
        QVERIFY(fixture.pins.verifyPin(u"member-a"_s, u"2468"_s).ok());

        PinStore reopened(fixture.pins.directory());
        QVERIFY(reopened.verifyPin(u"member-a"_s, u"2468"_s).ok());
        QCOMPARE(reopened.verifyPin(u"member-b"_s, u"2468"_s).status, PinStore::Status::NoPin);

        QCOMPARE(fixture.pins.changePin(u"member-a"_s, u"2468"_s, u"12"_s).status,
                 PinStore::Status::InvalidPin);
        PinStore::Result changed = fixture.pins.changePin(u"member-a"_s, u"0000"_s, u"1357"_s);
        QCOMPARE(changed.status, PinStore::Status::Wrong);
        QVERIFY(changed.error.contains(u"current PIN"_s, Qt::CaseInsensitive));
        changed = fixture.pins.changePin(u"member-a"_s, u"2468"_s, u"1357"_s);
        QVERIFY2(changed.ok(), qPrintable(changed.error));
        QCOMPARE(fixture.pins.verifyPin(u"member-a"_s, u"2468"_s).status, PinStore::Status::Wrong);
        QVERIFY(fixture.pins.verifyPin(u"member-a"_s, u"1357"_s).ok());
    }

    void fiveWrongPinsLockOnlyThatMemberForSixtySeconds()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        QVERIFY(fixture.pins.setPin(u"member-a"_s, u"2468"_s).ok());
        QVERIFY(fixture.pins.setPin(u"member-b"_s, u"1357"_s).ok());

        QDateTime now = QDateTime::fromString(u"2026-12-18T12:00:00Z"_s, Qt::ISODate);
        QVERIFY(now.isValid());
        fixture.pins.setClock([&] { return now; });

        for (int attempt = 1; attempt <= 4; ++attempt) {
            const PinStore::Result result = fixture.pins.verifyPin(u"member-a"_s, u"0000"_s);
            QCOMPARE(result.status, PinStore::Status::Wrong);
            QCOMPARE(result.remainingAttempts, 5 - attempt);
        }
        const PinStore::Result fifth = fixture.pins.verifyPin(u"member-a"_s, u"0000"_s);
        QCOMPARE(fifth.status, PinStore::Status::Locked);
        QCOMPARE(fifth.lockedForSeconds, 60);
        QCOMPARE(fifth.remainingAttempts, 0);

        const PinStore::Result correctWhileLocked = fixture.pins.verifyPin(u"member-a"_s, u"2468"_s);
        QCOMPARE(correctWhileLocked.status, PinStore::Status::Locked);
        QCOMPARE(correctWhileLocked.lockedForSeconds, 60);
        int lockedSeconds = 0;
        QVERIFY(fixture.pins.isLocked(u"member-a"_s, &lockedSeconds));
        QCOMPARE(lockedSeconds, 60);
        QVERIFY(fixture.pins.verifyPin(u"member-b"_s, u"1357"_s).ok());

        now = now.addSecs(30);
        QCOMPARE(fixture.pins.verifyPin(u"member-a"_s, u"2468"_s).lockedForSeconds, 30);
        now = now.addSecs(29);
        QCOMPARE(fixture.pins.verifyPin(u"member-a"_s, u"2468"_s).lockedForSeconds, 1);
        now = now.addSecs(1);
        const PinStore::Result afterLock = fixture.pins.verifyPin(u"member-a"_s, u"0000"_s);
        QCOMPARE(afterLock.status, PinStore::Status::Wrong);
        QCOMPARE(afterLock.remainingAttempts, 4);
        QVERIFY(fixture.pins.verifyPin(u"member-a"_s, u"2468"_s).ok());

        PinStore reopened(fixture.pins.directory());
        reopened.setClock([&] { return now; });
        QVERIFY(reopened.verifyPin(u"member-a"_s, u"2468"_s).ok());
    }

    void clearingPinRequiresPhoneReapproval()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        const Member a = fixture.addMember(u"member-a"_s, u"subject-alice"_s, u"Alice"_s);
        QVERIFY(fixture.pins.setPin(a.id, u"2468"_s).ok());

        LocalHttpServer server;
        auto authorizeBody = std::make_shared<QByteArray>();
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                *authorizeBody = request.body;
                return jsonResponse(200, deviceAuthorization());
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(200, tokenResponse(u"new-access"_s, u"new-refresh"_s));
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, profile(u"subject-alice"_s, u"Alice Cooper"_s));
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.store);
        flow.setTimeScale(0.005);
        PinService service(fixture.pins, flow);
        MemberSettingsModel settings(fixture.store, fixture.pins, service, fixture.keyStorage);
        settings.setMemberId(a.id);
        QVERIFY(settings.hasPin());

        QSignalSpy finishedSpy(&settings, &MemberSettingsModel::clearPinFinished);
        settings.clearPin();
        QVERIFY(settings.clearingPin());
        QTRY_VERIFY_WITH_TIMEOUT(finishedSpy.count() == 1, 5000);
        QVERIFY(finishedSpy.at(0).at(0).toBool());
        QVERIFY(finishedSpy.at(0).at(1).toString().isEmpty());
        QVERIFY(!settings.clearingPin());
        QVERIFY(!fixture.pins.hasPin(a.id));
        QVERIFY(!QFileInfo::exists(fixture.pins.pinFilePath(a.id)));
        QVERIFY(settings.errorMessage().isEmpty());
        const auto tokens = fixture.store.loadTokens(a.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->accessToken, u"new-access"_s);
        QCOMPARE(tokens->refreshToken, u"new-refresh"_s);
        QCOMPARE(fixture.store.find(a.id)->displayName, u"Alice Cooper"_s);
        const QJsonObject authorizeJson = QJsonDocument::fromJson(*authorizeBody).object();
        QCOMPARE(authorizeJson.value(u"device_name"_s).toString(), defaultDeviceName());
    }

    void mismatchedReapprovalLeavesPinInPlace()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        const Member a = fixture.addMember(u"member-a"_s, u"subject-alice"_s, u"Alice"_s);
        QVERIFY(fixture.pins.setPin(a.id, u"2468"_s).ok());

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization());
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(200, tokenResponse(u"ben-access"_s, u"ben-refresh"_s));
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, profile(u"subject-ben"_s, u"Ben"_s));
            }
            if (request.path == "/api/oauth/revoke") {
                return jsonResponse(200, QJsonObject{});
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.store);
        flow.setTimeScale(0.005);
        PinService service(fixture.pins, flow);
        bool done = false;
        bool ok = true;
        QString error;
        service.requestClearPin(a.id, {}, [&](bool resultOk, const QString &resultError) {
            done = true;
            ok = resultOk;
            error = resultError;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QVERIFY(!ok);
        QVERIFY(!error.isEmpty());
        QVERIFY(fixture.pins.hasPin(a.id));
        QVERIFY(fixture.pins.verifyPin(a.id, u"2468"_s).ok());

        bool noPinDone = false;
        bool noPinOk = true;
        service.requestClearPin(u"member-without-pin"_s, {}, [&](bool resultOk, const QString &) {
            noPinDone = true;
            noPinOk = resultOk;
        });
        QVERIFY(noPinDone);
        QVERIFY(!noPinOk);
    }

    void memberSettingsShowsKeyStorageAndChangesPin()
    {
        Fixture fileFixture(TpmProbeResult::missing());
        QVERIFY(fileFixture.directory.isValid());
        const Member a = fileFixture.addMember(u"member-a"_s, u"subject-alice"_s, u"Alice"_s);

        LocalHttpServer unusedServer;
        unusedServer.setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(404, QJsonObject{});
        });
        ApiClient api;
        api.setBaseUrl(unusedServer.baseUrl());
        DeviceFlow flow(&api, fileFixture.keyStorage, fileFixture.store);
        PinService service(fileFixture.pins, flow);
        MemberSettingsModel settings(fileFixture.store, fileFixture.pins, service, fileFixture.keyStorage);
        settings.setMemberId(a.id);
        QCOMPARE(settings.displayName(), u"Alice"_s);
        QCOMPARE(settings.avatar(), u"gradient-violet"_s);
        QCOMPARE(settings.keyStorageBackend(), u"file"_s);
        QVERIFY(settings.keyStorageSummary().contains(u"Files"_s));
        QVERIFY(!settings.hasPin());

        QSignalSpy changedSpy(&settings, &MemberSettingsModel::changed);
        QVERIFY(settings.setPin(u"2468"_s));
        QVERIFY(settings.hasPin());
        QVERIFY(changedSpy.count() >= 1);
        QVERIFY(!settings.changePin(u"0000"_s, u"1357"_s));
        QVERIFY(settings.errorMessage().contains(u"incorrect"_s, Qt::CaseInsensitive));
        QVERIFY(settings.changePin(u"2468"_s, u"1357"_s));
        QVERIFY(settings.errorMessage().isEmpty());
        QVERIFY(fileFixture.pins.verifyPin(a.id, u"1357"_s).ok());

        Fixture tpmFixture(TpmProbeResult::ready(120.0));
        QVERIFY(tpmFixture.directory.isValid());
        ApiClient tpmApi;
        tpmApi.setBaseUrl(unusedServer.baseUrl());
        DeviceFlow tpmFlow(&tpmApi, tpmFixture.keyStorage, tpmFixture.store);
        PinService tpmService(tpmFixture.pins, tpmFlow);
        MemberSettingsModel tpmSettings(tpmFixture.store, tpmFixture.pins, tpmService, tpmFixture.keyStorage);
        QCOMPARE(tpmSettings.keyStorageBackend(), u"tpm2"_s);
        QVERIFY(tpmSettings.keyStorageSummary().contains(u"TPM"_s));
    }

    void removingMemberAlsoRemovesItsPin()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        const Member a = fixture.addMember(u"member-a"_s, u"subject-alice"_s, u"Alice"_s);
        QVERIFY(fixture.pins.setPin(a.id, u"2468"_s).ok());

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/revoke") return jsonResponse(200, QJsonObject{});
            return jsonResponse(404, QJsonObject{});
        });
        MemberManager manager(fixture.store, fixture.keyStorage, server.baseUrl());
        manager.setPinStore(&fixture.pins);
        bool done = false;
        bool ok = true;
        QString error;
        manager.removeMember(a.id, [&](bool resultOk, const QString &resultError) {
            done = true;
            ok = resultOk;
            error = resultError;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QVERIFY2(ok, qPrintable(error));
        QVERIFY(!fixture.pins.hasPin(a.id));
        QVERIFY(!QFileInfo::exists(fixture.pins.pinFilePath(a.id)));
    }
};

QTEST_GUILESS_MAIN(MemberPinTest)
#include "tst_member_pin.moc"
