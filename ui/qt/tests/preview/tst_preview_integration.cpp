#include "preview_server_fixture.h"

#include "core/active_member.h"
#include "core/catalog_detail_model.h"
#include "core/catalog_grid_model.h"
#include "core/catalog_home_model.h"
#include "core/catalog_search_model.h"
#include "core/device_flow.h"
#include "core/live_socket.h"
#include "core/member_api.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/playback_adapter.h"
#include "core/send_arbitrator.h"
#include "core/viewing_client.h"
#include "core/watch_together.h"

#include <QElapsedTimer>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QHash>
#include <QJsonArray>
#include <QJsonObject>
#include <QRegularExpression>
#include <QScopeGuard>
#include <QSet>
#include <QSignalSpy>
#include <QStringList>
#include <QSslCertificate>
#include <QSslConfiguration>
#include <QSslSocket>
#include <QTest>
#include <QUuid>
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

bool fetchDataArray(PreviewServerFixture &fixture, ApiClient &api, const QString &path,
                    QJsonArray &data, QString &error)
{
    ApiResponse response;
    if (!fixture.getJson(api, path, response, 15000, &error)) return false;
    if (!response.ok) {
        error = PreviewServerFixture::responseSummary(response);
        return false;
    }
    data = response.json.object().value(u"data"_s).toArray();
    return true;
}

QSet<QString> publicIdsOf(const QJsonArray &items)
{
    QSet<QString> ids;
    for (const QJsonValue &value : items) {
        const QString id = value.toObject().value(u"publicId"_s).toString();
        if (!id.isEmpty()) ids.insert(id);
    }
    return ids;
}

QString recentItemPublicId(const QJsonObject &recent)
{
    const QString albumId = recent.value(u"albumPublicId"_s).toString();
    if (!albumId.isEmpty()) return albumId;
    const QString songId = recent.value(u"songPublicId"_s).toString();
    return !songId.isEmpty() ? songId : recent.value(u"publicId"_s).toString();
}

class PreviewPlaybackAdapter : public PlaybackAdapter
{
public:
    PlaybackObservation observation{QStringLiteral("stopped"), 0.0, std::nullopt};
    int prepareCalls = 0;
    int startCalls = 0;
    int stopCalls = 0;

    void prepare(const PlaybackCommand &, PlaybackAdapterCallback done) override
    {
        ++prepareCalls;
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation = observation;
        done(result);
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        PlaybackAdapterResult result;
        result.ok = true;
        if (command.type == QStringLiteral("start") || command.type == QStringLiteral("play")) {
            ++startCalls;
            observation.observedState = QStringLiteral("playing");
        } else if (command.type == QStringLiteral("stop")) {
            observation.observedState = QStringLiteral("stopped");
        }
        result.observation = observation;
        done(result);
    }

    void stop(PlaybackAdapterCallback done) override
    {
        ++stopCalls;
        PlaybackAdapterResult result;
        result.ok = true;
        observation.observedState = QStringLiteral("stopped");
        result.observation = observation;
        done(result);
    }

    PlaybackObservation observe() override { return observation; }
};

class PreviewSenderPhone
{
public:
    PreviewSenderPhone(PreviewServerFixture &fixture, ApiClient &api, const QString &label)
        : fixture_(fixture)
        , api_(api)
        , label_(label)
        , deviceId_(QUuid::createUuid().toString(QUuid::WithoutBraces))
        , endpointId_(QUuid::createUuid().toString(QUuid::WithoutBraces))
    {
    }

    QString destinationId() const { return destinationId_; }
    QString incarnationId() const { return incarnationId_; }

    bool registerEndpoint(QString &error)
    {
        ApiResponse response;
        if (!fixture_.postJson(api_, u"/api/devices"_s,
                               QJsonObject{{u"deviceId"_s, deviceId_}, {u"name"_s, label_}},
                               response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Registering the sender device failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        if (!fixture_.postJson(api_, u"/api/session/endpoints"_s,
                               QJsonObject{
                                   {u"deviceId"_s, deviceId_},
                                   {u"endpointId"_s, endpointId_},
                                   {u"name"_s, label_},
                                   {u"kind"_s, u"browser"_s},
                                   {u"capabilities"_s, QJsonArray{u"song"_s, u"video"_s, u"volume"_s}},
                               },
                               response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Registering the sender endpoint failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        const QJsonObject data = response.json.object().value(u"data"_s).toObject();
        const QJsonObject endpoint = data.value(u"endpoint"_s).toObject();
        destinationId_ = endpoint.value(u"destinationId"_s).toString();
        incarnationId_ = endpoint.value(u"incarnationId"_s).toString();
        capability_ = endpoint.value(u"capability"_s).toString();
        if (destinationId_.isEmpty() || incarnationId_.isEmpty() || capability_.isEmpty()) {
            error = QStringLiteral("The sender endpoint registration lacks its identifiers: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        return true;
    }

    bool fetchSnapshot(QJsonObject &snapshot, QString &error)
    {
        ApiResponse response;
        if (!fixture_.getJsonWithHeaders(api_,
                                         u"/api/session/snapshot?incarnationId="_s + incarnationId_,
                                         endpointHeaders(), response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Reading the sender snapshot failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        snapshot = response.json.object().value(u"data"_s).toObject();
        return true;
    }

    bool playSong(const QString &songId, QString &error)
    {
        QJsonObject snapshot;
        if (!fetchSnapshot(snapshot, error)) return false;
        const QString active = snapshot.value(u"activeIncarnationId"_s).toString();
        if (!active.isEmpty() && active != incarnationId_) {
            error = QStringLiteral("The sender session already has another active runner %1.").arg(active);
            return false;
        }

        ApiResponse response;
        if (!fixture_.sendJsonWithHeaders(
                api_, "POST", u"/api/session/control"_s,
                QJsonObject{
                    {u"requestId"_s, QUuid::createUuid().toString(QUuid::WithoutBraces)},
                    {u"expectedRevision"_s, snapshot.value(u"revision"_s).toInt()},
                    {u"action"_s, u"load"_s},
                    {u"media"_s, QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, songId}}},
                    {u"queue"_s, QJsonArray{songId}},
                    {u"currentTrackIndex"_s, 0},
                    {u"position"_s, 0},
                    {u"desiredState"_s, u"playing"_s},
                    {u"incarnationId"_s, incarnationId_},
                },
                endpointHeaders(), response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Loading media on the sender session failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        const QJsonObject controlled = response.json.object().value(u"data"_s).toObject();
        if (controlled.value(u"media"_s).toObject().value(u"publicId"_s).toString() != songId) {
            error = QStringLiteral("The sender session did not select the requested song: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }

        transferRequestId_ = QUuid::createUuid().toString(QUuid::WithoutBraces);
        transferExpectedRevision_ = controlled.value(u"revision"_s).toInt();
        transferTargetId_ = incarnationId_;
        if (!fixture_.postJson(api_, u"/api/session/transfer"_s,
                               QJsonObject{{u"requestId"_s, transferRequestId_},
                                           {u"expectedRevision"_s, transferExpectedRevision_},
                                           {u"targetIncarnationId"_s, transferTargetId_}},
                               response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Starting the sender transfer to its phone failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }

        bool prepared = false;
        bool started = false;
        for (int step = 0; step < 4; ++step) {
            QJsonObject commandSnapshot;
            if (!fetchSnapshot(commandSnapshot, error)) return false;
            const QJsonArray commands = commandSnapshot.value(u"commands"_s).toArray();
            if (commands.isEmpty()) break;
            const QJsonObject command = commands.first().toObject();
            const QString type = command.value(u"type"_s).toString();
            QString outcome;
            if (type == u"prepare"_s) outcome = u"prepared"_s;
            else if (type == u"start"_s) outcome = u"started"_s;
            else {
                error = QStringLiteral("Unexpected sender endpoint command %1.").arg(type);
                return false;
            }
            QJsonObject ack{
                {u"commandId"_s, command.value(u"id"_s)},
                {u"attemptId"_s, command.value(u"attemptId"_s)},
                {u"revision"_s, command.value(u"revision"_s).toInt()},
                {u"incarnationId"_s, command.value(u"incarnationId"_s).toString()},
                {u"epoch"_s, command.value(u"epoch"_s).toInt()},
                {u"outcome"_s, outcome},
            };
            if (type == u"start"_s) ack.insert(u"position"_s, 0.0);
            if (!fixture_.sendJsonWithHeaders(api_, "POST", u"/api/session/ack"_s, ack,
                                              endpointHeaders(), response, 15000, &error)) {
                return false;
            }
            if (!response.ok || response.status != 200) {
                error = QStringLiteral("Acknowledging the sender %1 command failed: %2")
                            .arg(type, PreviewServerFixture::responseSummary(response));
                return false;
            }
            if (type == u"prepare"_s) prepared = true;
            else started = true;
        }
        if (!prepared || !started) {
            error = QStringLiteral("The sender endpoint did not receive both prepare (%1) and start (%2).")
                        .arg(prepared).arg(started);
            return false;
        }
        if (!fetchSnapshot(snapshot, error)) return false;
        if (snapshot.value(u"activeIncarnationId"_s).toString() != incarnationId_
            || !snapshot.value(u"transfer"_s).isNull()) {
            error = QStringLiteral("The sender phone did not become the active runner: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        return true;
    }

    bool serviceCommands(QString &error)
    {
        for (int step = 0; step < 6; ++step) {
            QJsonObject snapshot;
            if (!fetchSnapshot(snapshot, error)) return false;
            const QJsonArray commands = snapshot.value(u"commands"_s).toArray();
            if (commands.isEmpty()) return true;
            const QJsonObject command = commands.first().toObject();
            const QString type = command.value(u"type"_s).toString();
            QString outcome;
            if (type == u"quiesce"_s) outcome = u"quiesced"_s;
            else if (type == u"stop"_s) outcome = u"stopped"_s;
            else if (type == u"play"_s) outcome = u"playing"_s;
            else if (type == u"pause"_s) outcome = u"paused"_s;
            else if (type == u"load"_s || type == u"seek"_s || type == u"queue"_s
                     || type == u"volume"_s || type == u"subtitle"_s) {
                outcome = u"applied"_s;
            } else {
                error = QStringLiteral("Unexpected sender phone command %1.").arg(type);
                return false;
            }
            ApiResponse response;
            const QJsonObject ack{
                {u"commandId"_s, command.value(u"id"_s)},
                {u"attemptId"_s, command.value(u"attemptId"_s)},
                {u"revision"_s, command.value(u"revision"_s).toInt()},
                {u"incarnationId"_s, command.value(u"incarnationId"_s).toString()},
                {u"epoch"_s, command.value(u"epoch"_s).toInt()},
                {u"outcome"_s, outcome},
                {u"position"_s, snapshot.value(u"position"_s).toDouble(0.0)},
            };
            if (!fixture_.sendJsonWithHeaders(api_, "POST", u"/api/session/ack"_s, ack,
                                              endpointHeaders(), response, 15000, &error)) {
                return false;
            }
            if (!response.ok || response.status != 200) {
                error = QStringLiteral("Acknowledging the sender phone %1 command failed: %2")
                            .arg(type, PreviewServerFixture::responseSummary(response));
                return false;
            }
        }
        return true;
    }

    bool transferTo(const QString &targetIncarnationId, QString &error)
    {
        QJsonObject snapshot;
        if (!fetchSnapshot(snapshot, error)) return false;
        transferRequestId_ = QUuid::createUuid().toString(QUuid::WithoutBraces);
        transferExpectedRevision_ = snapshot.value(u"revision"_s).toInt();
        transferTargetId_ = targetIncarnationId;
        ApiResponse response;
        if (!fixture_.postJson(api_, u"/api/session/transfer"_s,
                               QJsonObject{{u"requestId"_s, transferRequestId_},
                                           {u"expectedRevision"_s, transferExpectedRevision_},
                                           {u"targetIncarnationId"_s, transferTargetId_}},
                               response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Sending from the member phone failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        return true;
    }

    bool waitTransferSettled(QJsonObject &snapshot, QString &error, int timeoutMs = 10000)
    {
        QElapsedTimer timer;
        timer.start();
        while (true) {
            ApiResponse response;
            if (!fixture_.postJson(api_, u"/api/session/transfer"_s,
                                   QJsonObject{{u"requestId"_s, transferRequestId_},
                                               {u"expectedRevision"_s, transferExpectedRevision_},
                                               {u"targetIncarnationId"_s, transferTargetId_}},
                                   response, 15000, &error)) {
                return false;
            }
            if (!response.ok || response.status != 200) {
                error = QStringLiteral("Reading the sender transfer result failed: ")
                        + PreviewServerFixture::responseSummary(response);
                return false;
            }
            snapshot = response.json.object().value(u"data"_s).toObject();
            const QJsonObject result = snapshot.value(u"transferResult"_s).toObject();
            const QString state = result.value(u"state"_s).toString();
            if (state == u"committed"_s || state == u"failed"_s) return true;
            if (timer.elapsed() >= timeoutMs) {
                error = QStringLiteral("The sender transfer did not settle; last state %1.").arg(state);
                return false;
            }
            QTest::qWait(25);
        }
    }

    bool close(QString &error)
    {
        if (closed_ || incarnationId_.isEmpty()) return true;
        QJsonObject snapshot;
        if (!fetchSnapshot(snapshot, error)) return false;
        ApiResponse response;
        const QJsonObject checkpoint{
            {u"revision"_s, snapshot.value(u"revision"_s).toInt()},
            {u"media"_s, snapshot.value(u"media"_s)},
            {u"currentTrackIndex"_s, snapshot.value(u"currentTrackIndex"_s).toInt()},
            {u"position"_s, snapshot.value(u"position"_s).toDouble(0.0)},
        };
        if (!fixture_.sendJsonWithHeaders(api_, "POST", u"/api/session/close"_s,
                                          QJsonObject{{u"incarnationId"_s, incarnationId_},
                                                      {u"checkpoint"_s, checkpoint}},
                                          endpointHeaders(), response, 15000, &error)) {
            return false;
        }
        if (!response.ok || response.status != 200) {
            error = QStringLiteral("Closing the sender phone endpoint failed: ")
                    + PreviewServerFixture::responseSummary(response);
            return false;
        }
        closed_ = true;
        return true;
    }

private:
    QList<QPair<QByteArray, QByteArray>> endpointHeaders() const
    {
        return {{QByteArrayLiteral("X-Baander-Playback-Endpoint"), capability_.toUtf8()}};
    }

    PreviewServerFixture &fixture_;
    ApiClient &api_;
    QString label_;
    QString deviceId_;
    QString endpointId_;
    QString destinationId_;
    QString incarnationId_;
    QString capability_;
    QString transferRequestId_;
    int transferExpectedRevision_ = 0;
    QString transferTargetId_;
    bool closed_ = false;
};

bool destinationHasCapabilities(const QJsonObject &destination, const QStringList &expected)
{
    QStringList actual;
    for (const QJsonValue &value : destination.value(u"capabilities"_s).toArray()) {
        actual.append(value.toString());
    }
    for (const QString &capability : expected) {
        if (!actual.contains(capability)) return false;
    }
    return true;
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
    void musicCatalogMatchesPreviewLibrary();
    void anotherMemberSendDeclinesAndRefusesBusyOnPreview();
    void acceptedMemberSendSwitchesMemberAndSweepsDestinationsOnPreview();
    void watchTogetherGroupSendPlaysOnPreview();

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
        const QJsonObject saved = preferences.json.object().value(u"data"_s).toObject();
        QVERIFY(saved.value(u"payload"_s).isObject());
        QVERIFY(saved.value(u"version"_s).isDouble());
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

void PreviewIntegrationTest::musicCatalogMatchesPreviewLibrary()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureUser(&error), qPrintable(error));
    const QString memberId = fixture_->userDevice().memberId;
    MemberApi memberApi(fixture_->store, fixture_->keyStorage, fixture_->baseUrl(), memberId);
    QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
    ApiClient *api = memberApi.client();

    ApiResponse albumsResponse;
    QVERIFY2(fixture_->getJson(*api, u"/api/albums/?limit=100&sort=title&order=asc"_s, albumsResponse,
                               15000, &error), qPrintable(error));
    QVERIFY2(albumsResponse.ok, qPrintable(PreviewServerFixture::responseSummary(albumsResponse)));
    const QJsonArray albums = albumsResponse.json.object().value(u"data"_s).toArray();
    ApiResponse songsResponse;
    QVERIFY2(fixture_->getJson(*api, u"/api/songs/?limit=100&sort=title&order=asc"_s, songsResponse,
                               15000, &error), qPrintable(error));
    QVERIFY2(songsResponse.ok, qPrintable(PreviewServerFixture::responseSummary(songsResponse)));
    const QJsonArray songs = songsResponse.json.object().value(u"data"_s).toArray();

    if (albums.isEmpty() && songs.isEmpty()) {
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
                 qPrintable(QStringLiteral("Search stayed %1: %2")
                                .arg(search.state(), search.errorMessage())));
        QVERIFY2(search.state() == u"noResults"_s,
                 qPrintable(QStringLiteral("Search state %1: %2")
                                .arg(search.state(), search.errorMessage())));
        QVERIFY2(search.errorMessage().isEmpty(), qPrintable(search.errorMessage()));
        QVERIFY(search.groups().isEmpty());
        QVERIFY(search.results().isEmpty());
    } else {
        QVERIFY2(!albums.isEmpty(), "The preview has songs but no albums; the catalog is incomplete.");
        QVERIFY2(!songs.isEmpty(), "The preview has albums but no songs; cannot seed playback.");

        QString albumId;
        QString albumTitle;
        QString albumCoverUrl;
        QString songId;
        QString songTitle;
        const auto pickAlbumSong = [&](bool requireCover) -> bool {
            for (const QJsonValue &value : albums) {
                const QJsonObject album = value.toObject();
                const QString id = album.value(u"publicId"_s).toString();
                const QString cover = album.value(u"coverImage"_s).toObject().value(u"url"_s).toString();
                if (id.isEmpty() || (requireCover && cover.isEmpty())) continue;
                for (const QJsonValue &songValue : songs) {
                    const QJsonObject song = songValue.toObject();
                    if (song.value(u"albumId"_s).toString() != id) continue;
                    const QString chosenSongId = song.value(u"publicId"_s).toString();
                    const QString chosenSongTitle = song.value(u"title"_s).toString();
                    const QString chosenTitle = album.value(u"title"_s).toString();
                    if (chosenSongId.isEmpty() || chosenSongTitle.isEmpty() || chosenTitle.isEmpty()) continue;
                    albumId = id;
                    albumTitle = chosenTitle;
                    albumCoverUrl = cover;
                    songId = chosenSongId;
                    songTitle = chosenSongTitle;
                    return true;
                }
            }
            return false;
        };
        if (!pickAlbumSong(true)) {
            QVERIFY2(pickAlbumSong(false), "No album in the populated preview has a visible song.");
        }

        ApiResponse loveResponse;
        QVERIFY2(fixture_->sendJson(*api, "PUT", u"/api/user/albums/loved/"_s + albumId,
                                    QJsonObject{}, loveResponse, 15000, &error),
                 qPrintable(error));
        QVERIFY2(loveResponse.ok && loveResponse.status == 200,
                 qPrintable(PreviewServerFixture::responseSummary(loveResponse)));
        const QJsonObject loveData = loveResponse.json.object().value(u"data"_s).toObject();
        QCOMPARE(loveData.value(u"albumPublicId"_s).toString(), albumId);
        QCOMPARE(loveData.value(u"favorited"_s).toBool(), true);

        ApiResponse playResponse;
        QVERIFY2(fixture_->postJson(*api, u"/api/activity/play"_s,
                                    QJsonObject{{u"songId"_s, songId}, {u"albumId"_s, albumId}},
                                    playResponse, 15000, &error),
                 qPrintable(error));
        QVERIFY2(playResponse.ok, qPrintable(PreviewServerFixture::responseSummary(playResponse)));
        QVERIFY2(playResponse.status == 201 || playResponse.status == 200,
                 qPrintable(PreviewServerFixture::responseSummary(playResponse)));
        const QJsonObject playData = playResponse.json.object().value(u"data"_s).toObject();
        QVERIFY(!playData.value(u"publicId"_s).toString().isEmpty());
        QCOMPARE(playData.value(u"songId"_s).toString(), songId);
        QCOMPARE(playData.value(u"albumId"_s).toString(), albumId);

        const QString playlistName = QStringLiteral("Qt preview ") + fixture_->runId();
        const QString playlistDescription = QStringLiteral("Qt preview integration playlist");
        ApiResponse playlistResponse;
        QVERIFY2(fixture_->postJson(*api, u"/api/playlists/"_s,
                                    QJsonObject{{u"name"_s, playlistName},
                                                {u"description"_s, playlistDescription}},
                                    playlistResponse, 15000, &error),
                 qPrintable(error));
        QVERIFY2(playlistResponse.ok && playlistResponse.status == 201,
                 qPrintable(PreviewServerFixture::responseSummary(playlistResponse)));
        const QJsonObject playlistData = playlistResponse.json.object();
        const QString playlistId = playlistData.value(u"publicId"_s).toString();
        QVERIFY(!playlistId.isEmpty());
        QCOMPARE(playlistData.value(u"name"_s).toString(), playlistName);
        QCOMPARE(playlistData.value(u"description"_s).toString(), playlistDescription);
        QCOMPARE(playlistData.value(u"songCount"_s).toInt(-1), 0);

        bool playlistDeleted = false;
        const auto deletePlaylist = [&]() -> bool {
            if (playlistDeleted || playlistId.isEmpty()) return true;
            ApiResponse deleted;
            QString deleteError;
            if (!fixture_->sendJson(*api, "DELETE", u"/api/playlists/"_s + playlistId,
                                    QJsonObject{}, deleted, 15000, &deleteError)) {
                qWarning().noquote() << "Could not delete the preview test playlist:" << deleteError;
                return false;
            }
            if (!deleted.ok || deleted.status != 204) {
                qWarning().noquote() << "Deleting the preview test playlist failed:"
                                     << PreviewServerFixture::responseSummary(deleted);
                return false;
            }
            playlistDeleted = true;
            return true;
        };
        const auto cleanupPlaylist = qScopeGuard([&] { deletePlaylist(); });
        Q_UNUSED(cleanupPlaylist);

        ApiResponse addSongResponse;
        QVERIFY2(fixture_->postJson(*api, u"/api/playlists/"_s + playlistId + u"/songs"_s,
                                    QJsonObject{{u"songId"_s, songId}}, addSongResponse, 15000, &error),
                 qPrintable(error));
        QVERIFY2(addSongResponse.ok && addSongResponse.status == 201,
                 qPrintable(PreviewServerFixture::responseSummary(addSongResponse)));
        QCOMPARE(addSongResponse.json.object().value(u"songId"_s).toString(), songId);
        QVERIFY(addSongResponse.json.object().value(u"position"_s).isDouble());

        QJsonArray recentData;
        QJsonArray addedData;
        QJsonArray notPlayedData;
        QJsonArray lovedData;
        QVERIFY2(fetchDataArray(*fixture_, *api, u"/api/user/recent?mediaType=music&limit=20"_s,
                                recentData, error), qPrintable(error));
        QVERIFY2(fetchDataArray(*fixture_, *api, u"/api/albums/?sort=added&order=desc&limit=20"_s,
                                addedData, error), qPrintable(error));
        QVERIFY2(fetchDataArray(*fixture_, *api, u"/api/user/albums/not-played"_s,
                                notPlayedData, error), qPrintable(error));
        QVERIFY2(fetchDataArray(*fixture_, *api, u"/api/user/albums/loved?page=1&limit=20"_s,
                                lovedData, error), qPrintable(error));

        bool recentHasPlay = false;
        for (const QJsonValue &value : recentData) {
            const QJsonObject recent = value.toObject();
            if (recent.value(u"songPublicId"_s).toString() == songId
                && recent.value(u"albumPublicId"_s).toString() == albumId) {
                recentHasPlay = true;
            }
        }
        QVERIFY2(recentHasPlay, "POST /api/activity/play was not listed by /api/user/recent.");
        QVERIFY2(!addedData.isEmpty(), "Recently added albums are empty on a populated preview.");
        QVERIFY2(!lovedData.isEmpty(), "The loved album was not listed by /api/user/albums/loved.");

        CatalogHomeModel home(api);
        home.reload();
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return home.state() == u"ready"_s || home.state() == u"emptyHome"_s
                            || home.state() == u"rowError"_s || home.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Music home stayed %1").arg(home.state())));
        QVERIFY2(home.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Music home state %1: %2")
                                .arg(home.state(), home.errorMessage())));
        QVERIFY2(home.errorMessage().isEmpty(), qPrintable(home.errorMessage()));

        QHash<QString, QVariantMap> rowById;
        for (const QVariant &value : home.rows()) {
            const QVariantMap row = value.toMap();
            const QString id = row.value(u"id"_s).toString();
            QVERIFY(!id.isEmpty());
            QVERIFY2(!rowById.contains(id), qPrintable(QStringLiteral("Duplicate Music home row %1").arg(id)));
            QVERIFY(!row.value(u"title"_s).toString().isEmpty());
            QCOMPARE(row.value(u"tileKind"_s).toString(), u"square"_s);
            const QVariantList items = row.value(u"items"_s).toList();
            QVERIFY2(!items.isEmpty(), qPrintable(QStringLiteral("Empty row %1 was not hidden").arg(id)));
            rowById.insert(id, row);
        }
        const QSet<QString> validRowIds{u"recentlyPlayed"_s, u"recentlyAdded"_s,
                                        u"notPlayed"_s, u"favourites"_s};
        for (const QString &id : rowById.keys()) {
            QVERIFY2(validRowIds.contains(id), qPrintable(QStringLiteral("Unexpected Music home row %1").arg(id)));
        }

        const QSet<QString> albumIds = publicIdsOf(albums);
        QSet<QString> catalogIds = albumIds;
        catalogIds.unite(publicIdsOf(songs));

        QVERIFY2(rowById.contains(u"recentlyPlayed"_s),
                 "Recently played row missing after recording a play.");
        {
            const QVariantMap row = rowById.value(u"recentlyPlayed"_s);
            QCOMPARE(row.value(u"title"_s).toString(), u"Recently played"_s);
            const QVariantList items = row.value(u"items"_s).toList();
            QCOMPARE(items.size(), recentData.size());
            bool hasSeed = false;
            for (const QVariant &itemValue : items) {
                const QVariantMap item = itemValue.toMap();
                QVERIFY(!item.value(u"publicId"_s).toString().isEmpty());
                QVERIFY(!item.value(u"title"_s).toString().isEmpty());
                QVERIFY2(catalogIds.contains(item.value(u"publicId"_s).toString()),
                         qPrintable(QStringLiteral("Recent row item %1 is not in the catalog")
                                        .arg(item.value(u"publicId"_s).toString())));
                if (item.value(u"publicId"_s).toString() == albumId
                    && item.value(u"title"_s).toString() == songTitle) {
                    hasSeed = true;
                }
            }
            QVERIFY2(hasSeed, "Recently played row does not contain the recorded song's album.");
        }
        {
            QVERIFY2(rowById.contains(u"recentlyAdded"_s),
                     "Recently added row missing with albums on the preview.");
            const QVariantMap row = rowById.value(u"recentlyAdded"_s);
            QCOMPARE(row.value(u"title"_s).toString(), u"Recently added"_s);
            const QVariantList items = row.value(u"items"_s).toList();
            QCOMPARE(items.size(), addedData.size());
            const QSet<QString> addedIds = publicIdsOf(addedData);
            bool hasSeed = false;
            for (const QVariant &itemValue : items) {
                const QVariantMap item = itemValue.toMap();
                QCOMPARE(item.value(u"kind"_s).toString(), u"album"_s);
                QVERIFY2(addedIds.contains(item.value(u"publicId"_s).toString()),
                         qPrintable(QStringLiteral("Recently added item %1 is not in the album list")
                                        .arg(item.value(u"publicId"_s).toString())));
                QVERIFY(!item.value(u"title"_s).toString().isEmpty());
                if (item.value(u"publicId"_s).toString() == albumId
                    && item.value(u"title"_s).toString() == albumTitle) {
                    hasSeed = true;
                }
            }
            QVERIFY2(hasSeed, "Recently added row does not contain the catalog album.");
        }
        if (notPlayedData.isEmpty()) {
            QVERIFY2(!rowById.contains(u"notPlayed"_s),
                     "An empty Not played row was shown; the backend lists albums last played over 90 days ago.");
        } else {
            QVERIFY2(rowById.contains(u"notPlayed"_s), "A non-empty Not played response was hidden.");
            const QVariantMap row = rowById.value(u"notPlayed"_s);
            QCOMPARE(row.value(u"title"_s).toString(), u"Not played in a while"_s);
            const QVariantList items = row.value(u"items"_s).toList();
            QCOMPARE(items.size(), notPlayedData.size());
            QSet<QString> expectedIds;
            for (const QJsonValue &value : notPlayedData) {
                expectedIds.insert(recentItemPublicId(value.toObject()));
            }
            for (const QVariant &itemValue : items) {
                const QVariantMap item = itemValue.toMap();
                QVERIFY2(expectedIds.contains(item.value(u"publicId"_s).toString()),
                         qPrintable(QStringLiteral("Not played item %1 is not in the API response")
                                        .arg(item.value(u"publicId"_s).toString())));
                QVERIFY(!item.value(u"title"_s).toString().isEmpty());
            }
        }
        {
            QVERIFY2(rowById.contains(u"favourites"_s), "Favourites row missing after loving an album.");
            const QVariantMap row = rowById.value(u"favourites"_s);
            QCOMPARE(row.value(u"title"_s).toString(), u"Favourites"_s);
            const QVariantList items = row.value(u"items"_s).toList();
            QCOMPARE(items.size(), lovedData.size());
            const QSet<QString> lovedIds = publicIdsOf(lovedData);
            bool hasSeed = false;
            for (const QVariant &itemValue : items) {
                const QVariantMap item = itemValue.toMap();
                QCOMPARE(item.value(u"kind"_s).toString(), u"album"_s);
                QVERIFY2(lovedIds.contains(item.value(u"publicId"_s).toString()),
                         qPrintable(QStringLiteral("Favourites item %1 is not in the loved list")
                                        .arg(item.value(u"publicId"_s).toString())));
                QVERIFY(!item.value(u"title"_s).toString().isEmpty());
                if (item.value(u"publicId"_s).toString() == albumId
                    && item.value(u"title"_s).toString() == albumTitle) {
                    hasSeed = true;
                }
            }
            QVERIFY2(hasSeed, "Favourites row does not contain the loved album.");
        }

        CatalogGridModel grid(api);
        grid.load(u"albums"_s);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return grid.state() == u"ready"_s || grid.state() == u"empty"_s
                            || grid.state() == u"rowError"_s || grid.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Albums grid stayed %1").arg(grid.state())));
        QVERIFY2(grid.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Albums grid %1: %2").arg(grid.state(), grid.errorMessage())));
        QVERIFY(grid.errorMessage().isEmpty());
        QCOMPARE(grid.kind(), u"albums"_s);
        QCOMPARE(grid.items().size(), albums.size());
        for (const QVariant &itemValue : grid.items()) {
            const QVariantMap item = itemValue.toMap();
            QCOMPARE(item.value(u"kind"_s).toString(), u"album"_s);
            QVERIFY(albumIds.contains(item.value(u"publicId"_s).toString()));
            QVERIFY(!item.value(u"title"_s).toString().isEmpty());
        }

        ApiResponse artistsResponse;
        QVERIFY2(fixture_->getJson(*api, u"/api/artists/?limit=100&sort=name&order=asc"_s,
                                   artistsResponse, 15000, &error), qPrintable(error));
        QVERIFY2(artistsResponse.ok, qPrintable(PreviewServerFixture::responseSummary(artistsResponse)));
        const QJsonArray artists = artistsResponse.json.object().value(u"data"_s).toArray();
        QVERIFY2(!artists.isEmpty(), "The populated preview has no visible artists.");
        grid.load(u"artists"_s);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return grid.state() == u"ready"_s || grid.state() == u"empty"_s
                            || grid.state() == u"rowError"_s || grid.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Artists grid stayed %1").arg(grid.state())));
        QVERIFY2(grid.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Artists grid %1: %2").arg(grid.state(), grid.errorMessage())));
        QVERIFY(grid.errorMessage().isEmpty());
        QCOMPARE(grid.kind(), u"artists"_s);
        QCOMPARE(grid.items().size(), artists.size());
        const QSet<QString> artistIds = publicIdsOf(artists);
        for (const QVariant &itemValue : grid.items()) {
            const QVariantMap item = itemValue.toMap();
            QCOMPARE(item.value(u"kind"_s).toString(), u"artist"_s);
            QVERIFY(artistIds.contains(item.value(u"publicId"_s).toString()));
            QVERIFY(!item.value(u"title"_s).toString().isEmpty());
        }

        QJsonArray playlistsData;
        QVERIFY2(fetchDataArray(*fixture_, *api, u"/api/playlists/?limit=100&offset=0"_s,
                                playlistsData, error), qPrintable(error));
        grid.load(u"playlists"_s);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return grid.state() == u"ready"_s || grid.state() == u"empty"_s
                            || grid.state() == u"rowError"_s || grid.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Playlists grid stayed %1").arg(grid.state())));
        QVERIFY2(grid.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Playlists grid %1: %2").arg(grid.state(), grid.errorMessage())));
        QVERIFY(grid.errorMessage().isEmpty());
        QCOMPARE(grid.kind(), u"playlists"_s);
        QCOMPARE(grid.items().size(), playlistsData.size());
        bool gridHasPlaylist = false;
        for (const QVariant &itemValue : grid.items()) {
            const QVariantMap item = itemValue.toMap();
            QCOMPARE(item.value(u"kind"_s).toString(), u"playlist"_s);
            QVERIFY(!item.value(u"publicId"_s).toString().isEmpty());
            QVERIFY(!item.value(u"title"_s).toString().isEmpty());
            if (item.value(u"publicId"_s).toString() == playlistId) {
                gridHasPlaylist = true;
                QCOMPARE(item.value(u"title"_s).toString(), playlistName);
                QCOMPARE(item.value(u"subtitle"_s).toString(), playlistDescription);
                QCOMPARE(item.value(u"songCount"_s).toInt(), 1);
            }
        }
        QVERIFY2(gridHasPlaylist, "The created playlist was not listed by the Playlists grid.");

        CatalogDetailModel detail(api);
        ApiResponse albumDetailResponse;
        QVERIFY2(fixture_->getJson(*api, u"/api/albums/"_s + albumId, albumDetailResponse, 15000, &error),
                 qPrintable(error));
        QVERIFY2(albumDetailResponse.ok, qPrintable(PreviewServerFixture::responseSummary(albumDetailResponse)));
        const QJsonObject albumDetailData = albumDetailResponse.json.object().value(u"data"_s).toObject();
        const QJsonArray albumSongs = albumDetailData.value(u"songs"_s).toArray();
        QVERIFY2(!albumSongs.isEmpty(), "The chosen album detail has no songs.");
        const QString detailCoverUrl = albumDetailData.value(u"coverImage"_s).toObject()
                                           .value(u"url"_s).toString();
        detail.load(u"album"_s, albumId);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return detail.state() == u"ready"_s || detail.state() == u"rowError"_s
                            || detail.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Album detail stayed %1").arg(detail.state())));
        QVERIFY2(detail.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Album detail %1: %2").arg(detail.state(), detail.errorMessage())));
        QVERIFY(detail.errorMessage().isEmpty());
        QCOMPARE(detail.title(), albumTitle);
        QVERIFY(!detail.subtitle().isEmpty());
        QCOMPARE(detail.tracks().size(), albumSongs.size());
        for (int i = 0; i < albumSongs.size(); ++i) {
            const QJsonObject expected = albumSongs.at(i).toObject();
            const QVariantMap track = detail.tracks().at(i).toMap();
            QCOMPARE(track.value(u"publicId"_s).toString(), expected.value(u"publicId"_s).toString());
            QCOMPARE(track.value(u"title"_s).toString(), expected.value(u"title"_s).toString());
            if (!detailCoverUrl.isEmpty()) {
                QCOMPARE(track.value(u"artworkUrl"_s).toString(), detailCoverUrl);
            }
        }
        if (!albumCoverUrl.isEmpty()) {
            QVERIFY2(albumCoverUrl == detailCoverUrl,
                     "The album list and album detail disagreed about the cover artwork URL.");
        }

        detail.load(u"playlist"_s, playlistId);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return detail.state() == u"ready"_s || detail.state() == u"rowError"_s
                            || detail.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Playlist detail stayed %1").arg(detail.state())));
        QVERIFY2(detail.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Playlist detail %1: %2")
                                .arg(detail.state(), detail.errorMessage())));
        QVERIFY(detail.errorMessage().isEmpty());
        QCOMPARE(detail.title(), playlistName);
        QCOMPARE(detail.description(), playlistDescription);
        QCOMPARE(detail.subtitle(), u"1 song"_s);
        QCOMPARE(detail.tracks().size(), 1);
        const QVariantMap playlistTrack = detail.tracks().at(0).toMap();
        QCOMPARE(playlistTrack.value(u"publicId"_s).toString(), songId);
        QCOMPARE(playlistTrack.value(u"title"_s).toString(), songTitle);

        const QStringList searchWords = albumTitle.split(QRegularExpression(u"[^\\p{L}\\p{N}]+"_s),
                                                         Qt::SkipEmptyParts);
        QString searchTerm = searchWords.isEmpty() ? albumTitle : searchWords.first();
        if (searchTerm.isEmpty()) searchTerm = songTitle;
        CatalogSearchModel search(api);
        search.search(searchTerm);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return search.state() == u"ready"_s || search.state() == u"noResults"_s
                            || search.state() == u"rowError"_s || search.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("Search for %1 stayed %2: %3")
                                .arg(searchTerm, search.state(), search.errorMessage())));
        QVERIFY2(search.state() == u"ready"_s,
                 qPrintable(QStringLiteral("Search for %1 was %2: %3")
                                .arg(searchTerm, search.state(), search.errorMessage())));
        QVERIFY2(search.errorMessage().isEmpty(), qPrintable(search.errorMessage()));
        QVERIFY2(!search.groups().isEmpty(), "Populated search returned no groups.");
        QVERIFY2(!search.results().isEmpty(), "Populated search returned no results.");
        const QSet<QString> musicGroupIds{u"albums"_s, u"artists"_s, u"songs"_s};
        const QSet<QString> musicResultKinds{u"album"_s, u"artist"_s, u"song"_s};
        int resultCount = 0;
        for (const QVariant &groupValue : search.groups()) {
            const QVariantMap group = groupValue.toMap();
            const QString id = group.value(u"id"_s).toString();
            QVERIFY2(musicGroupIds.contains(id),
                     qPrintable(QStringLiteral("Unexpected search group %1").arg(id)));
            QCOMPARE(group.value(u"kind"_s).toString(), id);
            QVERIFY(!group.value(u"title"_s).toString().isEmpty());
            const QVariantList items = group.value(u"items"_s).toList();
            QVERIFY(!items.isEmpty());
            resultCount += items.size();
            for (const QVariant &itemValue : items) {
                const QVariantMap item = itemValue.toMap();
                QVERIFY(!item.value(u"publicId"_s).toString().isEmpty());
                QVERIFY(!item.value(u"title"_s).toString().isEmpty());
                QVERIFY(musicResultKinds.contains(item.value(u"kind"_s).toString()));
            }
        }
        QCOMPARE(search.results().size(), resultCount);
        for (const QVariant &resultValue : search.results()) {
            const QVariantMap result = resultValue.toMap();
            QVERIFY(!result.value(u"publicId"_s).toString().isEmpty());
            QVERIFY(!result.value(u"title"_s).toString().isEmpty());
            QVERIFY(musicResultKinds.contains(result.value(u"kind"_s).toString()));
        }

        search.search(u"zzzznomatch"_s);
        QVERIFY2(PreviewServerFixture::waitUntil([&] {
                     return search.state() == u"noResults"_s || search.state() == u"rowError"_s
                            || search.state() == u"serverUnreachable"_s;
                 }, 10000),
                 qPrintable(QStringLiteral("No-match search stayed %1: %2")
                                .arg(search.state(), search.errorMessage())));
        QVERIFY2(search.state() == u"noResults"_s,
                 qPrintable(QStringLiteral("No-match search %1: %2")
                                .arg(search.state(), search.errorMessage())));
        QVERIFY2(search.errorMessage().isEmpty(), qPrintable(search.errorMessage()));
        QVERIFY(search.groups().isEmpty());
        QVERIFY(search.results().isEmpty());

        QVERIFY2(deletePlaylist(), "Could not delete the test playlist created on the preview.");
        QVERIFY(playlistDeleted);
    }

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

void PreviewIntegrationTest::anotherMemberSendDeclinesAndRefusesBusyOnPreview()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    QJsonArray songs;
    QVERIFY2(fetchDataArray(*fixture_, *fixture_->userPhone().api,
                            u"/api/songs/?limit=100&sort=title&order=asc"_s, songs, error),
             qPrintable(error));
    if (songs.isEmpty()) QSKIP("The preview catalog has no visible song for a send.");
    const QString songId = songs.first().toObject().value(u"publicId"_s).toString();
    QVERIFY(!songId.isEmpty());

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
        connect(session, &MemberLiveSession::errorOccurred, this,
                [&sessionErrors, id](const QString &message) {
                    sessionErrors.append(id + u": "_s + message);
                });
    });
    sessions.start();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return sessions.session(userId) != nullptr && sessions.session(adminId) != nullptr;
             }, 5000),
             qPrintable(u"Live sessions were not created: "_s + sessionErrors.join(u"; "_s)));
    MemberLiveSession *userSession = sessions.session(userId);
    MemberLiveSession *adminSession = sessions.session(adminId);
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return userSession->isConnected() && adminSession->isConnected()
                        && userSession->isRegistered() && adminSession->isRegistered();
             }, 25000),
             qPrintable(u"Live sessions did not register: "_s + sessionErrors.join(u"; "_s)));
    const PlaybackEndpointInfo userTvEndpoint = userSession->endpoint()->endpoint();
    const PlaybackEndpointInfo adminTvEndpoint = adminSession->endpoint()->endpoint();
    QVERIFY(userTvEndpoint.isValid());
    QVERIFY(adminTvEndpoint.isValid());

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

    SendArbitrator arbitrator(fixture_->store, active, &sessions, fixture_->pins);
    int wakes = 0;
    arbitrator.setWakeFunction([&wakes] { ++wakes; });
    QSignalSpy promptOpenedSpy(&arbitrator, &SendArbitrator::promptOpened);
    QSignalSpy promptDeclinedSpy(&arbitrator, &SendArbitrator::promptDeclined);
    QSignalSpy sendBusySpy(&arbitrator, &SendArbitrator::sendBusy);

    PreviewSenderPhone senderB(*fixture_, *fixture_->adminPhone().api,
                               QStringLiteral("Qt preview sender B"));
    QVERIFY2(senderB.registerEndpoint(error), qPrintable(error));
    const auto closeSenderB = qScopeGuard([&] {
        QString closeError;
        if (!senderB.close(closeError)) qWarning().noquote() << closeError;
    });
    Q_UNUSED(closeSenderB);
    QVERIFY2(senderB.playSong(songId, error), qPrintable(error));

    QJsonObject senderSnapshot;
    QVERIFY2(senderB.fetchSnapshot(senderSnapshot, error), qPrintable(error));
    QCOMPARE(senderSnapshot.value(u"activeIncarnationId"_s).toString(), senderB.incarnationId());
    QCOMPARE(senderSnapshot.value(u"desiredState"_s).toString(), u"playing"_s);
    QCOMPARE(senderSnapshot.value(u"observedState"_s).toString(), u"playing"_s);
    const QJsonArray senderDestinations = senderSnapshot.value(u"destinations"_s).toArray();
    const QJsonObject adminTvDestination = destinationById(senderDestinations, adminTvEndpoint.destinationId);
    QVERIFY(!adminTvDestination.isEmpty());
    QCOMPARE(adminTvDestination.value(u"incarnationId"_s).toString(), adminTvEndpoint.incarnationId);
    QCOMPARE(adminTvDestination.value(u"kind"_s).toString(), u"tv"_s);
    QCOMPARE(adminTvDestination.value(u"name"_s).toString(), fixture_->deviceName());
    QCOMPARE(adminTvDestination.value(u"available"_s).toBool(), true);
    QVERIFY(destinationHasCapabilities(adminTvDestination,
                                       QStringList{u"song"_s, u"video"_s, u"volume"_s, u"subtitle-rendering"_s}));
    const QJsonObject phoneDestination = destinationById(senderDestinations, senderB.destinationId());
    QVERIFY(!phoneDestination.isEmpty());
    QCOMPARE(phoneDestination.value(u"incarnationId"_s).toString(), senderB.incarnationId());
    QCOMPARE(phoneDestination.value(u"kind"_s).toString(), u"browser"_s);
    QCOMPARE(phoneDestination.value(u"available"_s).toBool(), true);

    QVERIFY2(senderB.transferTo(adminTvEndpoint.incarnationId, error), qPrintable(error));
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return arbitrator.promptOpen(); }, 10000),
             qPrintable(u"The TV prompt did not open: "_s + sessionErrors.join(u"; "_s)));
    QCOMPARE(arbitrator.promptSenderId(), adminId);
    QCOMPARE(arbitrator.promptSenderName(), fixture_->adminPhone().name);
    QVERIFY(arbitrator.promptTitle().contains(fixture_->adminPhone().name));
    QVERIFY(arbitrator.promptMessage().contains(fixture_->adminPhone().name));
    QVERIFY(arbitrator.promptRemainingSeconds() > 0);
    QVERIFY(arbitrator.promptRemainingSeconds() <= arbitrator.promptTimeoutSeconds());
    QCOMPARE(arbitrator.promptTimeoutSeconds(), 30);
    QCOMPARE(wakes, 1);
    QCOMPARE(promptOpenedSpy.count(), 1);
    QCOMPARE(active.memberId(), userId);
    QVERIFY(userSession->isRegistered());

    QJsonObject pendingSnapshot;
    QVERIFY2(senderB.fetchSnapshot(pendingSnapshot, error), qPrintable(error));
    const QJsonObject pendingTransfer = pendingSnapshot.value(u"transfer"_s).toObject();
    QCOMPARE(pendingTransfer.value(u"state"_s).toString(), u"preparing"_s);
    QCOMPARE(pendingTransfer.value(u"targetIncarnationId"_s).toString(), adminTvEndpoint.incarnationId);
    QCOMPARE(pendingSnapshot.value(u"activeIncarnationId"_s).toString(), senderB.incarnationId());

    QVERIFY(arbitrator.declinePrompt());
    QVERIFY(!arbitrator.promptOpen());
    QCOMPARE(promptDeclinedSpy.count(), 1);
    QCOMPARE(promptDeclinedSpy.at(0).at(0).toString(), adminId);
    QCOMPARE(promptDeclinedSpy.at(0).at(2).toBool(), false);
    QJsonObject declinedSnapshot;
    QVERIFY2(senderB.waitTransferSettled(declinedSnapshot, error), qPrintable(error));
    const QJsonObject declinedResult = declinedSnapshot.value(u"transferResult"_s).toObject();
    QCOMPARE(declinedResult.value(u"state"_s).toString(), u"failed"_s);
    QCOMPARE(declinedResult.value(u"rejectionReason"_s).toString(), u"declined_at_destination"_s);
    QVERIFY(declinedSnapshot.value(u"transfer"_s).isNull());
    QCOMPARE(declinedSnapshot.value(u"activeIncarnationId"_s).toString(), senderB.incarnationId());
    QCOMPARE(declinedSnapshot.value(u"desiredState"_s).toString(), u"playing"_s);
    QCOMPARE(declinedSnapshot.value(u"observedState"_s).toString(), u"playing"_s);
    QCOMPARE(arbitrator.acceptedPreparePending(), false);
    QCOMPARE(active.memberId(), userId);
    QVERIFY(userSession->isRegistered());

    const PlaybackEndpointInfo oldUserTvEndpoint = userSession->endpoint()->endpoint();
    switchDone = false;
    switchOk = false;
    switchError.clear();
    active.switchTo(adminId, [&](bool ok, const QString &message) {
        switchDone = true;
        switchOk = ok;
        switchError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return switchDone; }, 15000),
             qPrintable(u"The member switch did not finish: "_s + sessionErrors.join(u"; "_s)));
    QVERIFY2(switchOk, qPrintable(switchError));
    QCOMPARE(active.memberId(), adminId);
    QVERIFY(userSession->isRegistered());
    const PlaybackEndpointInfo freshUserTvEndpoint = userSession->endpoint()->endpoint();
    QVERIFY(freshUserTvEndpoint.isValid());
    QCOMPARE(freshUserTvEndpoint.destinationId, oldUserTvEndpoint.destinationId);
    QVERIFY(freshUserTvEndpoint.incarnationId != oldUserTvEndpoint.incarnationId);
    QVERIFY(freshUserTvEndpoint.epoch > oldUserTvEndpoint.epoch);

    PreviewSenderPhone senderA(*fixture_, *fixture_->userPhone().api,
                               QStringLiteral("Qt preview sender A"));
    QVERIFY2(senderA.registerEndpoint(error), qPrintable(error));
    const auto closeSenderA = qScopeGuard([&] {
        QString closeError;
        if (!senderA.close(closeError)) qWarning().noquote() << closeError;
    });
    Q_UNUSED(closeSenderA);
    QVERIFY2(senderA.playSong(songId, error), qPrintable(error));

    QVERIFY2(senderA.transferTo(freshUserTvEndpoint.incarnationId, error), qPrintable(error));
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return arbitrator.promptOpen(); }, 10000),
             qPrintable(u"The second prompt did not open: "_s + sessionErrors.join(u"; "_s)));
    QCOMPARE(arbitrator.promptSenderId(), userId);
    QCOMPARE(arbitrator.promptSenderName(), fixture_->userPhone().name);
    QCOMPARE(promptOpenedSpy.count(), 2);
    QCOMPARE(wakes, 2);
    QCOMPARE(active.memberId(), adminId);

    QVERIFY2(senderB.transferTo(adminTvEndpoint.incarnationId, error), qPrintable(error));
    QJsonObject busySnapshot;
    QVERIFY2(senderB.waitTransferSettled(busySnapshot, error), qPrintable(error));
    const QJsonObject busyResult = busySnapshot.value(u"transferResult"_s).toObject();
    QCOMPARE(busyResult.value(u"state"_s).toString(), u"failed"_s);
    QCOMPARE(busyResult.value(u"rejectionReason"_s).toString(), u"destination_busy"_s);
    QVERIFY(busySnapshot.value(u"transfer"_s).isNull());
    QCOMPARE(busySnapshot.value(u"activeIncarnationId"_s).toString(), senderB.incarnationId());
    QCOMPARE(sendBusySpy.count(), 1);
    QCOMPARE(sendBusySpy.at(0).at(0).toString(), adminId);
    QVERIFY(arbitrator.promptOpen());
    QCOMPARE(arbitrator.promptSenderId(), userId);
    QCOMPARE(active.memberId(), adminId);

    QVERIFY(arbitrator.declinePrompt());
    QJsonObject secondDeclinedSnapshot;
    QVERIFY2(senderA.waitTransferSettled(secondDeclinedSnapshot, error), qPrintable(error));
    const QJsonObject secondDeclinedResult = secondDeclinedSnapshot.value(u"transferResult"_s).toObject();
    QCOMPARE(secondDeclinedResult.value(u"state"_s).toString(), u"failed"_s);
    QCOMPARE(secondDeclinedResult.value(u"rejectionReason"_s).toString(), u"declined_at_destination"_s);
    QVERIFY(secondDeclinedSnapshot.value(u"transfer"_s).isNull());
    QCOMPARE(secondDeclinedSnapshot.value(u"activeIncarnationId"_s).toString(), senderA.incarnationId());
    QCOMPARE(active.memberId(), adminId);
    QVERIFY(!arbitrator.promptOpen());

    QVERIFY2(senderA.close(error), qPrintable(error));
    QVERIFY2(senderB.close(error), qPrintable(error));
    bool shutdownDone = false;
    bool shutdownOk = false;
    QString shutdownError;
    sessions.shutdown([&](bool ok, const QString &message) {
        shutdownDone = true;
        shutdownOk = ok;
        shutdownError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
    QVERIFY2(shutdownOk, qPrintable(shutdownError));
}

void PreviewIntegrationTest::acceptedMemberSendSwitchesMemberAndSweepsDestinationsOnPreview()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    QJsonArray songs;
    QVERIFY2(fetchDataArray(*fixture_, *fixture_->userPhone().api,
                            u"/api/songs/?limit=100&sort=title&order=asc"_s, songs, error),
             qPrintable(error));
    if (songs.isEmpty()) QSKIP("The preview catalog has no visible song for a send.");
    const QString songId = songs.first().toObject().value(u"publicId"_s).toString();
    QVERIFY(!songId.isEmpty());

    PreviewPlaybackAdapter adapterB;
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
        connect(session, &MemberLiveSession::errorOccurred, this,
                [&sessionErrors, id](const QString &message) {
                    sessionErrors.append(id + u": "_s + message);
                });
    });
    sessions.start();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return sessions.session(userId) != nullptr && sessions.session(adminId) != nullptr;
             }, 5000),
             qPrintable(u"Live sessions were not created: "_s + sessionErrors.join(u"; "_s)));
    MemberLiveSession *userSession = sessions.session(userId);
    MemberLiveSession *adminSession = sessions.session(adminId);
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return userSession->isConnected() && adminSession->isConnected()
                        && userSession->isRegistered() && adminSession->isRegistered();
             }, 25000),
             qPrintable(u"Live sessions did not register: "_s + sessionErrors.join(u"; "_s)));
    const PlaybackEndpointInfo userTvEndpoint = userSession->endpoint()->endpoint();
    const PlaybackEndpointInfo adminTvEndpoint = adminSession->endpoint()->endpoint();
    QVERIFY(userTvEndpoint.isValid());
    QVERIFY(adminTvEndpoint.isValid());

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

    SendArbitrator arbitrator(fixture_->store, active, &sessions, fixture_->pins);
    int wakes = 0;
    arbitrator.setWakeFunction([&wakes] { ++wakes; });
    QSignalSpy promptAcceptedSpy(&arbitrator, &SendArbitrator::promptAccepted);
    QSignalSpy promptDeclinedSpy(&arbitrator, &SendArbitrator::promptDeclined);
    QSignalSpy sendStartedSpy(&arbitrator, &SendArbitrator::sendStarted);

    PreviewSenderPhone senderB(*fixture_, *fixture_->adminPhone().api,
                               QStringLiteral("Qt preview sender B"));
    QVERIFY2(senderB.registerEndpoint(error), qPrintable(error));
    const auto closeSenderB = qScopeGuard([&] {
        QString closeError;
        if (!senderB.close(closeError)) qWarning().noquote() << closeError;
    });
    Q_UNUSED(closeSenderB);
    QVERIFY2(senderB.playSong(songId, error), qPrintable(error));
    adminSession->setAdapter(&adapterB);

    QVERIFY2(senderB.transferTo(adminTvEndpoint.incarnationId, error), qPrintable(error));
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return arbitrator.promptOpen(); }, 10000),
             qPrintable(u"The TV prompt did not open: "_s + sessionErrors.join(u"; "_s)));
    QCOMPARE(arbitrator.promptSenderId(), adminId);
    QCOMPARE(wakes, 1);
    QCOMPARE(active.memberId(), userId);

    QVERIFY(arbitrator.acceptPrompt());
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return active.memberId() == adminId; }, 15000),
             qPrintable(u"The accepted send did not switch the member: "_s + sessionErrors.join(u"; "_s)));
    QString serviceError;
    bool serviceFailed = false;
    const bool endpointStarted = PreviewServerFixture::waitUntil([&] {
        if (!serviceFailed && adapterB.prepareCalls >= 1
            && !senderB.serviceCommands(serviceError)) {
            serviceFailed = true;
            return true;
        }
        return adapterB.prepareCalls == 1 && adapterB.startCalls == 1
               && !arbitrator.acceptedPreparePending();
    }, 15000);
    QVERIFY2(!serviceFailed, qPrintable(serviceError));
    QVERIFY2(endpointStarted,
             qPrintable(u"The TV endpoint did not prepare and start: "_s + sessionErrors.join(u"; "_s)));
    QCOMPARE(adapterB.prepareCalls, 1);
    QCOMPARE(adapterB.startCalls, 1);
    QVERIFY(!arbitrator.promptOpen());
    QCOMPARE(promptAcceptedSpy.count(), 1);
    QCOMPARE(promptAcceptedSpy.at(0).at(0).toString(), adminId);
    QCOMPARE(promptDeclinedSpy.count(), 0);
    QVERIFY(sendStartedSpy.count() >= 1);
    QCOMPARE(sendStartedSpy.at(0).at(0).toString(), adminId);
    QCOMPARE(sendStartedSpy.at(0).at(2).toBool(), true);
    QVERIFY(userSession->isRegistered());
    const PlaybackEndpointInfo freshUserTvEndpoint = userSession->endpoint()->endpoint();
    QVERIFY(freshUserTvEndpoint.isValid());
    QCOMPARE(freshUserTvEndpoint.destinationId, userTvEndpoint.destinationId);
    QVERIFY(freshUserTvEndpoint.incarnationId != userTvEndpoint.incarnationId);
    QVERIFY(freshUserTvEndpoint.epoch > userTvEndpoint.epoch);
    QVERIFY(adminSession->isRegistered());
    QCOMPARE(adminSession->endpoint()->endpoint().incarnationId, adminTvEndpoint.incarnationId);

    QJsonObject acceptedSnapshot;
    QVERIFY2(senderB.waitTransferSettled(acceptedSnapshot, error), qPrintable(error));
    const QJsonObject transferResult = acceptedSnapshot.value(u"transferResult"_s).toObject();
    QCOMPARE(transferResult.value(u"state"_s).toString(), u"committed"_s);
    QVERIFY(transferResult.value(u"rejectionReason"_s).toString().isEmpty());
    QVERIFY(acceptedSnapshot.value(u"transfer"_s).isNull());
    QCOMPARE(acceptedSnapshot.value(u"activeIncarnationId"_s).toString(), adminTvEndpoint.incarnationId);
    QCOMPARE(acceptedSnapshot.value(u"activeDestinationId"_s).toString(), adminTvEndpoint.destinationId);
    QCOMPARE(acceptedSnapshot.value(u"media"_s).toObject().value(u"kind"_s).toString(), u"song"_s);
    QCOMPARE(acceptedSnapshot.value(u"media"_s).toObject().value(u"publicId"_s).toString(), songId);
    QCOMPARE(acceptedSnapshot.value(u"desiredState"_s).toString(), u"playing"_s);
    QCOMPARE(acceptedSnapshot.value(u"observedState"_s).toString(), u"playing"_s);

    const QJsonArray adminDestinations = acceptedSnapshot.value(u"destinations"_s).toArray();
    const QJsonObject adminTvDestination = destinationById(adminDestinations, adminTvEndpoint.destinationId);
    QVERIFY(!adminTvDestination.isEmpty());
    QCOMPARE(adminTvDestination.value(u"incarnationId"_s).toString(), adminTvEndpoint.incarnationId);
    QCOMPARE(adminTvDestination.value(u"kind"_s).toString(), u"tv"_s);
    QCOMPARE(adminTvDestination.value(u"name"_s).toString(), fixture_->deviceName());
    QCOMPARE(adminTvDestination.value(u"available"_s).toBool(), true);
    QVERIFY(destinationHasCapabilities(adminTvDestination,
                                       QStringList{u"song"_s, u"video"_s, u"volume"_s, u"subtitle-rendering"_s}));
    const QJsonObject senderPhoneDestination = destinationById(adminDestinations, senderB.destinationId());
    QVERIFY(!senderPhoneDestination.isEmpty());
    QCOMPARE(senderPhoneDestination.value(u"incarnationId"_s).toString(), senderB.incarnationId());
    QCOMPARE(senderPhoneDestination.value(u"kind"_s).toString(), u"browser"_s);
    QCOMPARE(senderPhoneDestination.value(u"available"_s).toBool(), true);
    QVERIFY(destinationById(adminDestinations, userTvEndpoint.destinationId).isEmpty());
    QSet<QString> adminAvailableDestinations;
    const QStringList destinationKinds{u"tv"_s, u"browser"_s};
    for (const QJsonValue &value : adminDestinations) {
        const QJsonObject destination = value.toObject();
        if (!destination.value(u"available"_s).toBool()) continue;
        const QString destinationId = destination.value(u"destinationId"_s).toString();
        QVERIFY(!destinationId.isEmpty());
        QVERIFY(!adminAvailableDestinations.contains(destinationId));
        adminAvailableDestinations.insert(destinationId);
        QVERIFY(!destination.value(u"name"_s).toString().isEmpty());
        QVERIFY(destinationKinds.contains(destination.value(u"kind"_s).toString()));
        QVERIFY(!destination.value(u"capabilities"_s).toArray().isEmpty());
    }
    QVERIFY(adminAvailableDestinations.contains(adminTvEndpoint.destinationId));
    QVERIFY(adminAvailableDestinations.contains(senderB.destinationId()));

    ApiResponse userSnapshotResponse;
    QVERIFY2(fixture_->getJson(*fixture_->userPhone().api, u"/api/session/snapshot"_s,
                               userSnapshotResponse, 15000, &error),
             qPrintable(error));
    QVERIFY2(userSnapshotResponse.ok, qPrintable(PreviewServerFixture::responseSummary(userSnapshotResponse)));
    const QJsonObject userSnapshot = userSnapshotResponse.json.object().value(u"data"_s).toObject();
    const QJsonArray userDestinations = userSnapshot.value(u"destinations"_s).toArray();
    const QJsonObject freshUserTvDestination = destinationById(userDestinations,
                                                               freshUserTvEndpoint.destinationId);
    QVERIFY(!freshUserTvDestination.isEmpty());
    QCOMPARE(freshUserTvDestination.value(u"incarnationId"_s).toString(),
             freshUserTvEndpoint.incarnationId);
    QCOMPARE(freshUserTvDestination.value(u"kind"_s).toString(), u"tv"_s);
    QCOMPARE(freshUserTvDestination.value(u"name"_s).toString(), fixture_->deviceName());
    QCOMPARE(freshUserTvDestination.value(u"available"_s).toBool(), true);
    QVERIFY(destinationHasCapabilities(freshUserTvDestination,
                                       QStringList{u"song"_s, u"video"_s, u"volume"_s, u"subtitle-rendering"_s}));
    QVERIFY(destinationById(userDestinations, adminTvEndpoint.destinationId).isEmpty());
    QVERIFY(userSnapshot.value(u"activeIncarnationId"_s).isNull());

    QVERIFY2(senderB.close(error), qPrintable(error));
    bool shutdownDone = false;
    bool shutdownOk = false;
    QString shutdownError;
    sessions.shutdown([&](bool ok, const QString &message) {
        shutdownDone = true;
        shutdownOk = ok;
        shutdownError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
    QVERIFY2(shutdownOk, qPrintable(shutdownError));
}

void PreviewIntegrationTest::watchTogetherGroupSendPlaysOnPreview()
{
    QVERIFY(fixture_ != nullptr);
    QString error;
    QVERIFY2(fixture_->ensureBoth(&error), qPrintable(error));
    const QString userId = fixture_->userDevice().memberId;
    const QString adminId = fixture_->adminDevice().memberId;

    QJsonArray songs;
    QVERIFY2(fetchDataArray(*fixture_, *fixture_->userPhone().api,
                            u"/api/songs/?limit=100&sort=title&order=asc"_s, songs, error),
             qPrintable(error));
    if (songs.isEmpty()) QSKIP("The preview catalog has no visible song for a group send.");
    const QString songId = songs.first().toObject().value(u"publicId"_s).toString();
    QVERIFY(!songId.isEmpty());

    PreviewPlaybackAdapter adapterB;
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
        connect(session, &MemberLiveSession::errorOccurred, this,
                [&sessionErrors, id](const QString &message) {
                    sessionErrors.append(id + u": "_s + message);
                });
    });
    sessions.start();
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return sessions.session(userId) != nullptr && sessions.session(adminId) != nullptr;
             }, 5000),
             qPrintable(u"Live sessions were not created: "_s + sessionErrors.join(u"; "_s)));
    MemberLiveSession *userSession = sessions.session(userId);
    MemberLiveSession *adminSession = sessions.session(adminId);
    QVERIFY2(PreviewServerFixture::waitUntil([&] {
                 return userSession->isConnected() && adminSession->isConnected()
                        && userSession->isRegistered() && adminSession->isRegistered();
             }, 25000),
             qPrintable(u"Live sessions did not register: "_s + sessionErrors.join(u"; "_s)));
    const PlaybackEndpointInfo userTvEndpoint = userSession->endpoint()->endpoint();
    const PlaybackEndpointInfo adminTvEndpoint = adminSession->endpoint()->endpoint();
    QVERIFY(userTvEndpoint.isValid());
    QVERIFY(adminTvEndpoint.isValid());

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

    WatchTogether group(fixture_->store);
    QVERIFY(group.start(QStringList{userId, adminId}, userId));
    QCOMPARE(group.starterId(), userId);

    SendArbitrator arbitrator(fixture_->store, active, &sessions, fixture_->pins);
    arbitrator.setGroupState(&group);
    int wakes = 0;
    arbitrator.setWakeFunction([&wakes] { ++wakes; });
    QSignalSpy openedSpy(&arbitrator, &SendArbitrator::promptOpened);
    QSignalSpy acceptedSpy(&arbitrator, &SendArbitrator::promptAccepted);
    QSignalSpy declinedSpy(&arbitrator, &SendArbitrator::promptDeclined);
    QSignalSpy startedSpy(&arbitrator, &SendArbitrator::sendStarted);

    PreviewSenderPhone senderB(*fixture_, *fixture_->adminPhone().api,
                               QStringLiteral("Qt preview sender B"));
    QVERIFY2(senderB.registerEndpoint(error), qPrintable(error));
    const auto closeSenderB = qScopeGuard([&] {
        QString closeError;
        if (!senderB.close(closeError)) qWarning().noquote() << closeError;
    });
    Q_UNUSED(closeSenderB);
    QVERIFY2(senderB.playSong(songId, error), qPrintable(error));
    adminSession->setAdapter(&adapterB);

    QVERIFY2(senderB.transferTo(adminTvEndpoint.incarnationId, error), qPrintable(error));
    QString serviceError;
    bool serviceFailed = false;
    const bool groupStarted = PreviewServerFixture::waitUntil([&] {
        if (!serviceFailed && adapterB.prepareCalls >= 1
            && !senderB.serviceCommands(serviceError)) {
            serviceFailed = true;
            return true;
        }
        return active.memberId() == adminId && adapterB.prepareCalls == 1
               && adapterB.startCalls == 1 && group.starterId() == adminId
               && !arbitrator.acceptedPreparePending();
    }, 15000);
    QVERIFY2(!serviceFailed, qPrintable(serviceError));
    QVERIFY2(groupStarted,
             qPrintable(u"The group send did not play on the TV: "_s + sessionErrors.join(u"; "_s)));
    QVERIFY(!arbitrator.promptOpen());
    QCOMPARE(openedSpy.count(), 0);
    QCOMPARE(acceptedSpy.count(), 0);
    QCOMPARE(declinedSpy.count(), 0);
    QCOMPARE(wakes, 1);
    QVERIFY(startedSpy.count() >= 1);
    QCOMPARE(startedSpy.at(0).at(0).toString(), adminId);
    QCOMPARE(startedSpy.at(0).at(2).toBool(), false);
    QVERIFY(group.isWatchingTogether());
    QCOMPARE(group.starterId(), adminId);
    QCOMPARE(group.memberIds().size(), 2);
    QVERIFY(group.memberIds().contains(userId));
    QVERIFY(group.memberIds().contains(adminId));
    QVERIFY(userSession->isRegistered());
    const PlaybackEndpointInfo freshUserTvEndpoint = userSession->endpoint()->endpoint();
    QVERIFY(freshUserTvEndpoint.isValid());
    QCOMPARE(freshUserTvEndpoint.destinationId, userTvEndpoint.destinationId);
    QVERIFY(freshUserTvEndpoint.incarnationId != userTvEndpoint.incarnationId);
    QVERIFY(freshUserTvEndpoint.epoch > userTvEndpoint.epoch);

    QJsonObject committedSnapshot;
    QVERIFY2(senderB.waitTransferSettled(committedSnapshot, error), qPrintable(error));
    const QJsonObject transferResult = committedSnapshot.value(u"transferResult"_s).toObject();
    QCOMPARE(transferResult.value(u"state"_s).toString(), u"committed"_s);
    QVERIFY(committedSnapshot.value(u"transfer"_s).isNull());
    QCOMPARE(committedSnapshot.value(u"activeIncarnationId"_s).toString(), adminTvEndpoint.incarnationId);
    QCOMPARE(committedSnapshot.value(u"activeDestinationId"_s).toString(), adminTvEndpoint.destinationId);
    QCOMPARE(committedSnapshot.value(u"media"_s).toObject().value(u"publicId"_s).toString(), songId);
    QCOMPARE(committedSnapshot.value(u"desiredState"_s).toString(), u"playing"_s);
    QCOMPARE(committedSnapshot.value(u"observedState"_s).toString(), u"playing"_s);

    ApiResponse userSnapshotResponse;
    QVERIFY2(fixture_->getJson(*fixture_->userPhone().api, u"/api/session/snapshot"_s,
                               userSnapshotResponse, 15000, &error),
             qPrintable(error));
    QVERIFY2(userSnapshotResponse.ok, qPrintable(PreviewServerFixture::responseSummary(userSnapshotResponse)));
    const QJsonObject userSnapshot = userSnapshotResponse.json.object().value(u"data"_s).toObject();
    QVERIFY(userSnapshot.value(u"activeIncarnationId"_s).isNull());
    QVERIFY(userSnapshot.value(u"observedState"_s).toString() != u"playing"_s);
    QVERIFY(group.isWatchingTogether());
    QCOMPARE(group.starterId(), adminId);

    QVERIFY2(senderB.close(error), qPrintable(error));
    bool shutdownDone = false;
    bool shutdownOk = false;
    QString shutdownError;
    sessions.shutdown([&](bool ok, const QString &message) {
        shutdownDone = true;
        shutdownOk = ok;
        shutdownError = message;
    });
    QVERIFY2(PreviewServerFixture::waitUntil([&] { return shutdownDone; }, 15000),
             "The live sessions did not shut down");
    QVERIFY2(shutdownOk, qPrintable(shutdownError));
}

QTEST_GUILESS_MAIN(PreviewIntegrationTest)
#include "tst_preview_integration.moc"
