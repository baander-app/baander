#include "preview_server_fixture.h"

#include "core/active_member.h"
#include "core/catalog_grid_model.h"
#include "core/catalog_home_model.h"
#include "core/catalog_search_model.h"
#include "core/device_flow.h"
#include "core/live_socket.h"
#include "core/member_api.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/send_arbitrator.h"
#include "core/viewing_client.h"
#include "core/watch_together.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonArray>
#include <QJsonObject>
#include <QSignalSpy>
#include <QSslCertificate>
#include <QSslConfiguration>
#include <QSslSocket>
#include <QTest>
#include <QUrl>
#include <QUrlQuery>

#include <sys/stat.h>

#include <memory>
#include <optional>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace preview_test;

namespace {

QJsonObject destinationByIncarnation(const QJsonArray &destinations, const QString &incarnationId)
{
    for (const QJsonValue &value : destinations) {
        const QJsonObject destination = value.toObject();
        if (destination.value(u"incarnationId"_s).toString() == incarnationId) return destination;
    }
    return {};
}

QJsonObject destinationById(const QJsonArray &destinations, const QString &destinationId)
{
    for (const QJsonValue &value : destinations) {
        const QJsonObject destination = value.toObject();
        if (destination.value(u"destinationId"_s).toString() == destinationId) return destination;
    }
    return {};
}

} // namespace

class PreviewIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase();
    void cleanupTestCase();
    void deviceFlowApprovalAddsMemberAndListsSignedInDevice();
    void storedMemberClientReadsPreferencesAndRefreshes();
    void twoMembersGetLiveSocketsAndEndpointsAndCloseReports();
    void memberSwitchReleasesPreviousSessionOnPreview();
    void watchTogetherAndArbitratorSeamWithPreviewMembers();
    void musicCatalogShowsEmptyStateOnPreview();

private:
    std::unique_ptr<PreviewServerFixture> fixture_;
};

void PreviewIntegrationTest::initTestCase()
{
    const QString rawUrl = qEnvironmentVariable("BAANDER_QT_PREVIEW_URL").trimmed();
    if (rawUrl.isEmpty()) {
        QSKIP("Set BAANDER_QT_PREVIEW_URL to the isolated preview URL from make preview-url.");
    }

    const QUrl url(rawUrl);
    if (!url.isValid() || url.host().isEmpty()
        || (url.scheme() != u"https"_s && url.scheme() != u"http"_s)) {
        QFAIL("BAANDER_QT_PREVIEW_URL must be an absolute HTTP(S) preview origin.");
    }
    const QString host = url.host().toLower();
    if (host == u"baander.test"_s || host == u"www.baander.test"_s
        || host == u"baander.app"_s || host.endsWith(u".baander.app"_s)) {
        QFAIL("Refusing the persistent or production host; pass the isolated preview subdomain from make preview-url.");
    }
    const bool previewSubdomain = host.endsWith(u".baander.test"_s) && host.size() > int(u".baander.test"_s.size());
    const bool loopback = host == u"localhost"_s || host == u"127.0.0.1"_s || host == u"::1"_s;
    if (!previewSubdomain && !loopback) {
        QFAIL("BAANDER_QT_PREVIEW_URL must name an isolated *.baander.test preview or a loopback preview server.");
    }
    if (!loopback && url.scheme() != u"https"_s) {
        QFAIL("A non-loopback preview origin must use https.");
    }

    const QString caFile = qEnvironmentVariable("SSL_CERT_FILE").trimmed();
    if (!caFile.isEmpty()) {
        const QFileInfo info(caFile);
        if (!info.exists() || !info.isReadable()) {
            QFAIL("SSL_CERT_FILE names a certificate file that cannot be read.");
        }
        const QList<QSslCertificate> certificates = QSslCertificate::fromPath(caFile);
        if (certificates.isEmpty()) {
            QFAIL("SSL_CERT_FILE does not contain a readable PEM certificate.");
        }
        QSslConfiguration configuration = QSslConfiguration::defaultConfiguration();
        QList<QSslCertificate> authorities = configuration.caCertificates();
        for (const QSslCertificate &certificate : certificates) authorities.append(certificate);
        configuration.setCaCertificates(authorities);
        configuration.setPeerVerifyMode(QSslSocket::VerifyPeer);
        QSslConfiguration::setDefaultConfiguration(configuration);
    } else if (!loopback) {
        qWarning("SSL_CERT_FILE is not set; the preview certificate must be trusted by the system CA store.");
    }

    QUrl origin;
    origin.setScheme(url.scheme());
    origin.setHost(url.host());
    origin.setPort(url.port());
    fixture_ = std::make_unique<PreviewServerFixture>(origin);
    QVERIFY2(fixture_->isValid(), "Could not create the temporary preview fixture directory.");
    qInfo().noquote() << "Preview integration origin:" << origin.toString()
                      << "device:" << fixture_->deviceName();
}

void PreviewIntegrationTest::cleanupTestCase()
{
    fixture_.reset();
}

void PreviewIntegrationTest::deviceFlowApprovalAddsMemberAndListsSignedInDevice()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureUser(&error), qPrintable(error));

    const DeviceSignInResult &result = fixture_->userDevice();
    QCOMPARE(result.deviceName, fixture_->deviceName());
    QVERIFY(!result.userCode.isEmpty());
    QVERIFY(result.intervalSeconds > 0);
    QVERIFY(result.approved);
    QVERIFY(result.signedInSignal);

    const QUrl verificationUri(result.verificationUri);
    QVERIFY2(verificationUri.isValid(), qPrintable(result.verificationUri));
    QCOMPARE(verificationUri.path(), u"/device"_s);
    const QUrl verificationUriComplete(result.verificationUriComplete);
    QVERIFY2(verificationUriComplete.isValid(), qPrintable(result.verificationUriComplete));
    QCOMPARE(QUrlQuery(verificationUriComplete).queryItemValue(u"user_code"_s, QUrl::FullyDecoded),
             result.userCode);
    QVERIFY(!result.qrMatrix.isEmpty());
    QCOMPARE(result.qrMatrix, QrCode::encodeText(result.verificationUriComplete).toVariantList());

    QCOMPARE(result.pendingClientId, QString::fromLatin1(kTvDeviceClientId));
    QCOMPARE(result.pendingClientName, u"Bånder TV"_s);
    for (const QString &scope : QString::fromLatin1(kTvDeviceScopes).split(u' ', Qt::SkipEmptyParts)) {
        QVERIFY2(result.pendingScopes.contains(scope), qPrintable(QStringLiteral("Missing scope: ") + scope));
    }

    const auto found = fixture_->store.find(result.memberId);
    QVERIFY(found.has_value());
    const Member member = *found;
    QCOMPARE(member.subject, fixture_->userPhone().subject);
    QCOMPARE(member.displayName, fixture_->userPhone().name);
    QVERIFY(!member.needsApproval);
    QCOMPARE(member.keyBackend, KeyBackend::File);
    QVERIFY(fixture_->fileKeys.contains(member.keyId));
    QString keyError;
    QVERIFY2(fixture_->keyStorage.loadKey(member.keyId, member.keyBackend, &keyError) != nullptr,
             qPrintable(keyError));

    const auto tokens = fixture_->store.loadTokens(member.id);
    QVERIFY(tokens.has_value());
    QVERIFY(!tokens->accessToken.isEmpty());
    QVERIFY(!tokens->refreshToken.isEmpty());
    QVERIFY(tokens->expiresAt > QDateTime::currentDateTimeUtc().addSecs(3000));
    const QStringList scopes = tokens->scope.split(u' ', Qt::SkipEmptyParts);
    for (const QString &scope : QString::fromLatin1(kTvDeviceScopes).split(u' ', Qt::SkipEmptyParts)) {
        QVERIFY2(scopes.contains(scope), qPrintable(QStringLiteral("Token scope missing: ") + scope));
    }

    struct stat tokenStat {};
    const QString tokenPath = fixture_->store.tokenFilePath(member.id);
    QCOMPARE(::stat(QFile::encodeName(tokenPath).constData(), &tokenStat), 0);
    QCOMPARE(tokenStat.st_mode & 07777, 0600);
    struct stat keyStat {};
    const QString keyPath = fixture_->fileKeys.keyFilePath(member.keyId);
    QCOMPARE(::stat(QFile::encodeName(keyPath).constData(), &keyStat), 0);
    QCOMPARE(keyStat.st_mode & 07777, 0600);

    ApiResponse listResponse;
    QVERIFY2(fixture_->getJson(*fixture_->userPhone().api, u"/api/user/signed-in-devices"_s, listResponse,
                               15000, &error),
             qPrintable(error));
    QVERIFY2(listResponse.ok, qPrintable(PreviewServerFixture::responseSummary(listResponse)));
    QCOMPARE(listResponse.status, 200);
    bool listed = false;
    for (const QJsonValue &value : listResponse.json.object().value(u"data"_s).toArray()) {
        const QJsonObject entry = value.toObject();
        if (entry.value(u"deviceName"_s).toString() != fixture_->deviceName()) continue;
        listed = true;
        QCOMPARE(entry.value(u"clientName"_s).toString(), u"Bånder TV"_s);
        QVERIFY(!entry.value(u"chainId"_s).toString().isEmpty());
        QVERIFY(entry.value(u"lastUsedAt"_s).isString());
    }
    QVERIFY2(listed, "The signed-in-devices list did not contain this run's device name.");
}

void PreviewIntegrationTest::storedMemberClientReadsPreferencesAndRefreshes()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureUser(&error), qPrintable(error));
    const QString memberId = fixture_->userDevice().memberId;

    MemberApi memberApi(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(), memberId);
    QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
    ApiResponse preferences;
    QVERIFY2(fixture_->getJson(*memberApi.client(), u"/api/user/player-preferences/"_s, preferences, 15000, &error),
             qPrintable(error));
    QVERIFY2(preferences.status == 200 || preferences.status == 204,
             qPrintable(PreviewServerFixture::responseSummary(preferences)));
    QVERIFY2(preferences.ok || preferences.status == 204,
             qPrintable(PreviewServerFixture::responseSummary(preferences)));
    if (preferences.status == 200) {
        QVERIFY(preferences.json.object().value(u"payload"_s).isObject());
        QVERIFY(preferences.json.object().value(u"version"_s).isDouble());
    }

    const auto originalTokens = fixture_->store.loadTokens(memberId);
    QVERIFY(originalTokens.has_value());
    TokenPair expiredTokens = *originalTokens;
    expiredTokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(-3600);
    QVERIFY2(fixture_->store.saveTokens(memberId, expiredTokens, &error), qPrintable(error));

    MemberApi refreshingApi(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(), memberId);
    QVERIFY2(refreshingApi.isReady(), qPrintable(refreshingApi.error()));
    QSignalSpy tokensChangedSpy(refreshingApi.client(), &ApiClient::tokensChanged);
    ApiResponse refreshedPreferences;
    QVERIFY2(fixture_->getJson(*refreshingApi.client(), u"/api/user/player-preferences/"_s,
                               refreshedPreferences, 25000, &error),
             qPrintable(error));
    QVERIFY2(refreshedPreferences.status == 200 || refreshedPreferences.status == 204,
             qPrintable(PreviewServerFixture::responseSummary(refreshedPreferences)));
    QCOMPARE(tokensChangedSpy.count(), 1);
    const auto refreshedTokens = fixture_->store.loadTokens(memberId);
    QVERIFY(refreshedTokens.has_value());
    QVERIFY(refreshedTokens->accessToken != expiredTokens.accessToken);
    QVERIFY(!refreshedTokens->refreshToken.isEmpty());
    QVERIFY(refreshedTokens->expiresAt > QDateTime::currentDateTimeUtc().addSecs(3000));
    QCOMPARE(refreshedTokens->accessToken, refreshingApi.client()->tokens().accessToken);
}

void PreviewIntegrationTest::twoMembersGetLiveSocketsAndEndpointsAndCloseReports()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    MemberLiveSessions sessions(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(),
                                fixture_->deviceId(), fixture_->deviceName());
    QStringList sessionErrors;
    connect(&sessions, &MemberLiveSessions::memberError, this,
            [&sessionErrors](const QString &id, const QString &message) {
                sessionErrors.append(id + u": "_s + message);
            });
    connect(&sessions, &MemberLiveSessions::sessionStarted, this, [&](const QString &id) {
        MemberLiveSession *session = sessions.session(id);
        if (session == nullptr) return;
        connect(session, &MemberLiveSession::errorOccurred, this, [&sessionErrors, id](const QString &message) {
            sessionErrors.append(id + u": "_s + message);
        });
    });

    sessions.start();
    MemberLiveSession *userSession = nullptr;
    MemberLiveSession *adminSession = nullptr;
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 userSession = sessions.session(userId);
                 adminSession = sessions.session(adminId);
                 return userSession != nullptr && adminSession != nullptr;
             }, 5000),
             qPrintable(u"Live sessions were not created: "_s + sessionErrors.join(u"; "_s)));
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return userSession->isConnected() && adminSession->isConnected();
             }, 25000),
             qPrintable(u"Live sockets did not connect: "_s + sessionErrors.join(u"; "_s)));
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return userSession->isRegistered() && adminSession->isRegistered();
             }, 25000),
             qPrintable(u"Live endpoints did not register: "_s + sessionErrors.join(u"; "_s)));

    MemberLiveSession *members[2] = {userSession, adminSession};
    QString destinationIds[2];
    PlaybackEndpointInfo endpoints[2];
    for (int i = 0; i < 2; ++i) {
        MemberLiveSession *session = members[i];
        const QString label = i == 0 ? u"user"_s : u"admin"_s;
        QVERIFY(session->isConnected());
        QVERIFY(session->isRegistered());
        QCOMPARE(session->deviceId(), fixture_->deviceId());
        QCOMPARE(session->deviceName(), fixture_->deviceName());
        QCOMPARE(session->pageId(), processPageIdentity());
        QCOMPARE(session->socket()->origin(), serializedOrigin(fixture_->baseUrl()));
        const PlaybackEndpointInfo endpoint = session->endpoint()->endpoint();
        QVERIFY2(endpoint.isValid(), qPrintable(label + u" endpoint is invalid"_s));
        endpoints[i] = endpoint;
        destinationIds[i] = endpoint.destinationId;

        const QJsonObject snapshot = session->endpoint()->snapshot();
        QCOMPARE(snapshot.value(u"schemaVersion"_s).toInt(), 1);
        QVERIFY(!snapshot.value(u"publicId"_s).toString().isEmpty());
        QVERIFY(snapshot.value(u"revision"_s).toInt(-1) >= 0);
        QVERIFY(snapshot.value(u"activeIncarnationId"_s).isNull());
        const QJsonArray destinations = snapshot.value(u"destinations"_s).toArray();
        const QJsonObject own = destinationByIncarnation(destinations, endpoint.incarnationId);
        QVERIFY2(!own.isEmpty(), qPrintable(label + u" snapshot lacks its own destination"_s));
        QCOMPARE(own.value(u"destinationId"_s).toString(), endpoint.destinationId);
        QCOMPARE(own.value(u"name"_s).toString(), fixture_->deviceName());
        QCOMPARE(own.value(u"kind"_s).toString(), u"tv"_s);
        QCOMPARE(own.value(u"epoch"_s).toInt(), endpoint.epoch);
        QCOMPARE(own.value(u"available"_s).toBool(), true);
        const QJsonArray capabilities = own.value(u"capabilities"_s).toArray();
        QStringList capabilityNames;
        for (const QJsonValue &value : capabilities) capabilityNames.append(value.toString());
        QVERIFY(capabilityNames.contains(u"song"_s));
        QVERIFY(capabilityNames.contains(u"video"_s));
        QVERIFY(capabilityNames.contains(u"volume"_s));
        QVERIFY(capabilityNames.contains(u"subtitle-rendering"_s));
        QVERIFY(destinationByIncarnation(destinations, endpoints[i == 0 ? 1 : 0].incarnationId).isEmpty());
    }
    QVERIFY(destinationIds[0] != destinationIds[1]);

    for (MemberLiveSession *session : members) {
        bool gotPong = false;
        const QMetaObject::Connection connection = connect(
            session->socket(), &LiveSocket::messageReceived, this, [&gotPong](const QJsonObject &message) {
                if (message.value(u"type"_s).toString() == u"pong"_s) gotPong = true;
            });
        QVERIFY(session->socket()->send(QJsonObject{{u"type"_s, u"ping"_s}}));
        QVERIFY2(PreviewServerFixture::waitUntil([&] { return gotPong; }, 5000),
                 "The live socket did not answer ping");
        disconnect(connection);
    }

    PlaybackEndpointInfo closingEndpoints[2] = {endpoints[0], endpoints[1]};
    bool shutdownDone = false;
    bool shutdownOk = false;
    QString shutdownError;
    sessions.shutdown([&](bool ok, const QString &shutdownMessage) {
        shutdownDone = true;
        shutdownOk = ok;
        shutdownError = shutdownMessage;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
    QVERIFY2(shutdownOk, qPrintable(shutdownError));
    QVERIFY(!userSession->isConnected());
    QVERIFY(!adminSession->isConnected());
    QVERIFY(!userSession->isRegistered());
    QVERIFY(!adminSession->isRegistered());

    for (int i = 0; i < 2; ++i) {
        MemberLiveSession *session = members[i];
        ApiResponse snapshotResponse;
        QVERIFY2(fixture_->getJson(*session->apiClient(), u"/api/session/snapshot"_s, snapshotResponse,
                                   15000, &error),
                 qPrintable(error));
        QVERIFY2(snapshotResponse.ok, qPrintable(PreviewServerFixture::responseSummary(snapshotResponse)));
        const QJsonArray destinations = snapshotResponse.json.object()
                                            .value(u"data"_s).toObject()
                                            .value(u"destinations"_s).toArray();
        const QJsonObject closedDestination = destinationById(destinations, closingEndpoints[i].destinationId);
        QVERIFY2(!closedDestination.isEmpty(), "Closed destination missing from snapshot");
        QCOMPARE(closedDestination.value(u"incarnationId"_s).toString(), closingEndpoints[i].incarnationId);
        QCOMPARE(closedDestination.value(u"available"_s).toBool(), false);
        QCOMPARE(closedDestination.value(u"observedState"_s).toString(), u"stopped"_s);
    }
}

void PreviewIntegrationTest::memberSwitchReleasesPreviousSessionOnPreview()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    MemberLiveSessions sessions(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(),
                                fixture_->deviceId(), fixture_->deviceName());
    QStringList sessionErrors;
    connect(&sessions, &MemberLiveSessions::sessionStarted, this, [&](const QString &id) {
        MemberLiveSession *session = sessions.session(id);
        if (session == nullptr) return;
        connect(session, &MemberLiveSession::errorOccurred, this, [&sessionErrors, id](const QString &message) {
            sessionErrors.append(id + u": "_s + message);
        });
    });
    sessions.start();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 MemberLiveSession *user = sessions.session(userId);
                 MemberLiveSession *admin = sessions.session(adminId);
                 return user != nullptr && admin != nullptr
                        && user->isRegistered() && admin->isRegistered();
             }, 25000),
             qPrintable(u"Live sessions did not register: "_s + sessionErrors.join(u"; "_s)));

    MemberLiveSession *userSession = sessions.session(userId);
    MemberLiveSession *adminSession = sessions.session(adminId);
    const PlaybackEndpointInfo adminEndpoint = adminSession->endpoint()->endpoint();

    ActiveMember active(fixture_->store, &sessions);
    bool switchDone = false;
    bool switchOk = false;
    QString switchError;
    active.switchTo(userId, [&](bool ok, const QString &message) {
        switchDone = true;
        switchOk = ok;
        switchError = message;
    });
    QVERIFY(switchDone);
    QVERIFY2(switchOk, qPrintable(switchError));
    QCOMPARE(active.memberId(), userId);

    const PlaybackEndpointInfo oldUserEndpoint = userSession->endpoint()->endpoint();
    switchDone = false;
    switchOk = false;
    switchError.clear();
    active.switchTo(adminId, [&](bool ok, const QString &message) {
        switchDone = true;
        switchOk = ok;
        switchError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return switchDone; }, 15000),
             qPrintable(u"Member switch did not finish: "_s + sessionErrors.join(u"; "_s)));
    QVERIFY2(switchOk, qPrintable(switchError));
    QCOMPARE(active.memberId(), adminId);

    QVERIFY(userSession->isConnected());
    QVERIFY(userSession->isRegistered());
    const PlaybackEndpointInfo freshUserEndpoint = userSession->endpoint()->endpoint();
    QVERIFY(freshUserEndpoint.isValid());
    QCOMPARE(freshUserEndpoint.destinationId, oldUserEndpoint.destinationId);
    QVERIFY(freshUserEndpoint.incarnationId != oldUserEndpoint.incarnationId);
    QVERIFY(freshUserEndpoint.epoch > oldUserEndpoint.epoch);
    QVERIFY(!freshUserEndpoint.capability.isEmpty());
    QVERIFY(freshUserEndpoint.capability != oldUserEndpoint.capability);
    QCOMPARE(adminSession->endpoint()->endpoint().incarnationId, adminEndpoint.incarnationId);

    ApiResponse snapshotResponse;
    QVERIFY2(fixture_->getJson(*userSession->apiClient(), u"/api/session/snapshot"_s, snapshotResponse,
                               15000, &error),
             qPrintable(error));
    QVERIFY2(snapshotResponse.ok, qPrintable(PreviewServerFixture::responseSummary(snapshotResponse)));
    const QJsonObject snapshot = snapshotResponse.json.object().value(u"data"_s).toObject();
    const QJsonObject freshDestination = destinationById(snapshot.value(u"destinations"_s).toArray(),
                                                         oldUserEndpoint.destinationId);
    QVERIFY(!freshDestination.isEmpty());
    QCOMPARE(freshDestination.value(u"incarnationId"_s).toString(), freshUserEndpoint.incarnationId);
    QCOMPARE(freshDestination.value(u"epoch"_s).toInt(), freshUserEndpoint.epoch);
    QCOMPARE(freshDestination.value(u"available"_s).toBool(), true);
    QVERIFY(snapshot.value(u"activeIncarnationId"_s).isNull());

    bool shutdownDone = false;
    sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
}

void PreviewIntegrationTest::watchTogetherAndArbitratorSeamWithPreviewMembers()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    MemberLiveSessions sessions(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(),
                                fixture_->deviceId(), fixture_->deviceName());
    sessions.start();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 MemberLiveSession *user = sessions.session(userId);
                 MemberLiveSession *admin = sessions.session(adminId);
                 return user != nullptr && admin != nullptr
                        && user->isRegistered() && admin->isRegistered();
             }, 25000),
             "Live sessions did not register for the watching-together seam");

    ActiveMember active(fixture_->store, &sessions);
    active.switchTo(userId);
    WatchTogether group(fixture_->store);
    QVERIFY(group.start(QStringList{userId, adminId}, userId));
    QCOMPARE(group.memberIds(), QStringList({userId, adminId}));
    QCOMPARE(group.starterId(), userId);
    QCOMPARE(group.creditedMemberIds(u"movie"_s), QStringList({userId, adminId}));
    QCOMPARE(group.creditedMemberIds(u"episode"_s), QStringList({userId, adminId}));
    QCOMPARE(group.creditedMemberIds(u"music"_s), QStringList({userId}));

    SendArbitrator arbitrator(fixture_->store, active, &sessions, fixture_->pins);
    arbitrator.setGroupState(&group);
    QVERIFY(!arbitrator.promptOpen());
    QCOMPARE(arbitrator.prepareGateCalls(), 0);
    QVERIFY(sessions.session(userId)->isRegistered());
    QVERIFY(sessions.session(adminId)->isRegistered());

    group.setStarter(adminId);
    QCOMPARE(group.starterId(), adminId);
    group.setPlaybackActive(true);
    QVERIFY(!group.leaveMember(adminId));
    QVERIFY(!group.lastError().isEmpty());
    QVERIFY(group.leaveMember(userId));
    QVERIFY(!group.isWatchingTogether());
    QVERIFY(group.memberIds().isEmpty());
    QVERIFY(group.creditedMemberIds(u"movie"_s).isEmpty());

    bool shutdownDone = false;
    sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
}

void PreviewIntegrationTest::musicCatalogShowsEmptyStateOnPreview()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureUser(&error), qPrintable(error));
    const QString memberId = fixture_->userDevice().memberId;
    MemberApi memberApi(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(), memberId);
    QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
    ApiClient *api = memberApi.client();

    CatalogHomeModel home(api);
    home.reload();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return home.state() == u"emptyHome"_s || home.state() == u"rowError"_s
                        || home.state() == u"serverUnreachable"_s;
             }, 10000),
             qPrintable(QStringLiteral("Music home stayed %1").arg(home.state())));
    QCOMPARE(home.state(), u"emptyHome"_s);
    QVERIFY2(home.errorMessage().isEmpty(), qPrintable(home.errorMessage()));
    QVERIFY(home.rows().isEmpty());

    CatalogGridModel grid(api);
    for (const QString &kind : {u"albums"_s, u"artists"_s, u"playlists"_s}) {
        grid.load(kind);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return grid.state() == u"empty"_s || grid.state() == u"rowError"_s
                            || grid.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("%1 grid stayed %2").arg(kind, grid.state())));
        QCOMPARE(grid.state(), u"empty"_s);
        QVERIFY2(grid.errorMessage().isEmpty(), qPrintable(grid.errorMessage()));
        QVERIFY(grid.items().isEmpty());
    }

    CatalogSearchModel search(api);
    search.search(u"abba"_s);
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return search.state() == u"noResults"_s || search.state() == u"rowError"_s
                        || search.state() == u"serverUnreachable"_s;
             }, 10000),
             qPrintable(QStringLiteral("Search stayed %1: %2").arg(search.state(), search.errorMessage())));
    QVERIFY2(search.state() == u"noResults"_s,
             qPrintable(QStringLiteral("Search state %1: %2").arg(search.state(), search.errorMessage())));
    QVERIFY2(search.errorMessage().isEmpty(), qPrintable(search.errorMessage()));
    QVERIFY(search.groups().isEmpty());
    QVERIFY(search.results().isEmpty());

    ViewingClient viewing(api);
    bool continueDone = false;
    bool continueOk = false;
    QList<ViewingItem> continueItems;
    QString continueError;
    viewing.fetchContinueWatching(u"movie"_s, [&](bool ok, const QList<ViewingItem> &items, const QString &message) {
        continueDone = true;
        continueOk = ok;
        continueItems = items;
        continueError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return continueDone; }, 10000),
             "Continue Watching request did not finish");
    QVERIFY2(continueOk, qPrintable(continueError));
    QVERIFY(continueItems.isEmpty());

    bool upNextDone = false;
    bool upNextOk = false;
    QList<ViewingItem> upNextItems;
    QString upNextError;
    viewing.fetchUpNext([&](bool ok, const QList<ViewingItem> &items, const QString &message) {
        upNextDone = true;
        upNextOk = ok;
        upNextItems = items;
        upNextError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return upNextDone; }, 10000),
             "Up Next request did not finish");
    QVERIFY2(upNextOk, qPrintable(upNextError));
    QVERIFY(upNextItems.isEmpty());
}

QTEST_GUILESS_MAIN(PreviewIntegrationTest)
#include "tst_preview_integration.moc"
