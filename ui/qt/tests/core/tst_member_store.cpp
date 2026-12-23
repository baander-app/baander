#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_manager.h"
#include "core/member_store.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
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

struct StoreFixture {
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore store;

    explicit StoreFixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
    {
    }

    Member addMember(const QString &id, const QString &subject, const QString &name, const QString &keyId)
    {
        const auto key = fileStore.create(keyId);
        Q_ASSERT(key != nullptr);
        Member member;
        member.id = id;
        member.subject = subject;
        member.displayName = name;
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

class MemberStoreTest : public QObject
{
    Q_OBJECT

private slots:
    void persistsMembersAndTokenFilesPrivately()
    {
        StoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        Member member;
        member.id = u"member-a"_s;
        member.subject = u"subject-a"_s;
        member.displayName = u"Alice"_s;
        member.avatar = u"gradient-violet"_s;
        member.keyId = u"key-a"_s;
        member.keyBackend = KeyBackend::Tpm;
        member.needsApproval = true;
        QString error;
        QVERIFY2(fixture.store.add(member, &error), qPrintable(error));

        TokenPair tokens;
        tokens.accessToken = u"access-a"_s;
        tokens.refreshToken = u"refresh-a"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library"_s;
        QVERIFY2(fixture.store.saveTokens(member.id, tokens, &error), qPrintable(error));

        struct stat memberStat {};
        QCOMPARE(::stat(QFile::encodeName(fixture.store.membersFilePath()).constData(), &memberStat), 0);
        QCOMPARE(memberStat.st_mode & 07777, 0600);
        struct stat tokenStat {};
        const QString tokenPath = fixture.store.tokenFilePath(member.id);
        QCOMPARE(::stat(QFile::encodeName(tokenPath).constData(), &tokenStat), 0);
        QCOMPARE(tokenStat.st_mode & 07777, 0600);

        MemberStore reloaded(fixture.store.directory());
        QCOMPARE(reloaded.count(), 1);
        const Member stored = reloaded.members().first();
        QCOMPARE(stored.id, member.id);
        QCOMPARE(stored.subject, member.subject);
        QCOMPARE(stored.displayName, member.displayName);
        QCOMPARE(stored.avatar, member.avatar);
        QCOMPARE(stored.keyId, member.keyId);
        QVERIFY(stored.keyBackend == KeyBackend::Tpm);
        QVERIFY(stored.needsApproval);
        const auto loadedTokens = reloaded.loadTokens(member.id, &error);
        QVERIFY2(loadedTokens.has_value(), qPrintable(error));
        QCOMPARE(loadedTokens->accessToken, tokens.accessToken);
        QCOMPARE(loadedTokens->refreshToken, tokens.refreshToken);
        QCOMPARE(loadedTokens->scope, tokens.scope);
        QCOMPARE(loadedTokens->expiresAt.toSecsSinceEpoch(), tokens.expiresAt.toSecsSinceEpoch());
        QVERIFY(reloaded.findBySubject(u"subject-a"_s).has_value());
        QVERIFY(reloaded.find(u"member-b"_s) == std::nullopt);

        QVERIFY(reloaded.setNeedsApproval(member.id, false));
        QVERIFY(!reloaded.find(member.id)->needsApproval);
        QVERIFY(reloaded.remove(member.id));
        QVERIFY(!QFileInfo::exists(tokenPath));
        QVERIFY(!QFileInfo::exists(reloaded.membersFilePath()));
    }

    void removingAMemberRevokesItsChainAndDeletesKeyAndTokenFiles()
    {
        StoreFixture fixture;
        QVERIFY(fixture.directory.isValid());
        const Member a = fixture.addMember(u"member-a"_s, u"subject-a"_s, u"Alice"_s, u"key-a"_s);
        const Member b = fixture.addMember(u"member-b"_s, u"subject-b"_s, u"Bob"_s, u"key-b"_s);
        const QString tokenPathA = fixture.store.tokenFilePath(a.id);

        LocalHttpServer server;
        auto revokeCount = std::make_shared<int>(0);
        auto revokeBody = std::make_shared<QByteArray>();
        auto revokeAuthorization = std::make_shared<QByteArray>();
        auto revokeDpop = std::make_shared<QByteArray>();
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/revoke") {
                ++*revokeCount;
                *revokeBody = request.body;
                *revokeAuthorization = request.headers.value("authorization");
                *revokeDpop = request.headers.value("dpop");
                return jsonResponse(200, QJsonObject{});
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberManager manager(fixture.store, fixture.keyStorage, server.baseUrl());
        QSignalSpy removedSpy(&manager, &MemberManager::memberRemoved);
        bool callbackDone = false;
        bool callbackOk = false;
        QString callbackError;
        manager.removeMember(a.id, [&](bool ok, const QString &error) {
            callbackDone = true;
            callbackOk = ok;
            callbackError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(callbackDone, 5000);

        QVERIFY2(callbackOk, qPrintable(callbackError));
        QCOMPARE(*revokeCount, 1);
        const QJsonObject body = QJsonDocument::fromJson(*revokeBody).object();
        QCOMPARE(body.value(u"token"_s).toString(), u"refresh-member-a"_s);
        QCOMPARE(QString::fromUtf8(*revokeAuthorization), u"DPoP access-member-a"_s);
        QVERIFY(!revokeDpop->isEmpty());
        QCOMPARE(removedSpy.count(), 1);
        QCOMPARE(removedSpy.at(0).at(0).toString(), a.id);

        QVERIFY(!fixture.fileStore.contains(a.keyId));
        QVERIFY(!QFileInfo::exists(tokenPathA));
        QVERIFY(!fixture.store.find(a.id).has_value());
        QVERIFY(fixture.store.find(b.id).has_value());
        QVERIFY(fixture.fileStore.contains(b.keyId));
        QVERIFY(QFileInfo::exists(fixture.store.tokenFilePath(b.id)));
    }
};

QTEST_GUILESS_MAIN(MemberStoreTest)
#include "tst_member_store.moc"
