#include "desktop/desktop_api.h"
#include "desktop/desktop_image_source.h"

#include "desktop_test_helpers.h"

#include <QDateTime>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QSignalSpy>
#include <QTest>
#include <QUrl>
#include <QUrlQuery>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::desktop;
using namespace desktop_test;

namespace {

bool waitOperation(QSignalSpy &spy, int start, const QString &operation, bool *ok = nullptr)
{
    if (!waitUntil([&] {
            for (int i = start; i < spy.count(); ++i) {
                if (spy.at(i).at(0).toString() == operation) return true;
            }
            return false;
        }, 5000)) {
        return false;
    }
    for (int i = start; i < spy.count(); ++i) {
        if (spy.at(i).at(0).toString() != operation) continue;
        if (ok != nullptr) *ok = spy.at(i).at(1).toBool();
        return true;
    }
    return false;
}

QJsonObject bodyOf(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

QVariantMap lastResponse(QSignalSpy &spy)
{
    if (spy.isEmpty()) return {};
    return spy.last().at(1).toMap();
}

} // namespace

class DesktopApiTest : public QObject
{
    Q_OBJECT

private slots:
    void imageSourceConversionRoundTripsProtectedImageUrl()
    {
        const QString url = u"https://baander.test/api/images/abc123/file?preset=thumb"_s;
        const QString source = baander::desktop::desktopImageSource(url);
        QVERIFY(source.startsWith(u"image://desktop/"_s));
        QCOMPARE(baander::desktop::decodeDesktopImageId(source.mid(QStringLiteral("image://desktop/").size())), url);
        QCOMPARE(baander::desktop::desktopImageSource(source), source);
        const QString sheet = u"/api/videos/video-1/timeline-preview?party=party-1"_s;
        const QString sheetSource = baander::desktop::desktopImageSource(sheet);
        QVERIFY(sheetSource.startsWith(u"image://desktop/"_s));
        QCOMPARE(baander::desktop::decodeDesktopImageId(sheetSource.mid(QStringLiteral("image://desktop/").size())),
                 sheet);
        const QString videoPage = u"/api/videos/video-1/playback-information"_s;
        QCOMPARE(baander::desktop::desktopImageSource(videoPage), videoPage);
        const QString external = u"https://cdn.baander.app/cover.jpg"_s;
        QCOMPARE(baander::desktop::desktopImageSource(external), external);
        const QVariantMap tree{
            {u"coverImage"_s, QVariantMap{{u"url"_s, url}}},
            {u"list"_s, QVariantList{url, external}},
        };
        const QVariantMap converted = baander::desktop::desktopImageVariant(tree).toMap();
        QCOMPARE(converted.value(u"coverImage"_s).toMap().value(u"url"_s).toString(), source);
        QCOMPARE(converted.value(u"list"_s).toList().at(0).toString(), source);
        QCOMPARE(converted.value(u"list"_s).toList().at(1).toString(), external);
    }

    void requestMethodsQueryBodyErrorsAndNetworkFailure()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();

        server.setHandler([user](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-api"_s, u"refresh-api"_s, user),
                                    {{"DPoP-Nonce", "api-nonce"}});
            }
            if (request.path == "/api/echo") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"path"_s, QString::fromUtf8(request.path)},
                    {u"target"_s, QString::fromUtf8(request.target)}}}});
            }
            if (request.path == "/api/items" && request.method == "POST") {
                return jsonResponse(201, QJsonObject{{u"data"_s, QJsonObject{{u"created"_s, true}}}});
            }
            if (request.path == "/api/items/abc" && request.method == "PUT") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"updated"_s, true}}}});
            }
            if (request.path == "/api/items/abc" && request.method == "PATCH") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"patched"_s, true}}}});
            }
            if (request.path == "/api/items/abc" && request.method == "DELETE") {
                return LocalHttpServer::Response{204, {}, {}};
            }
            if (request.path == "/api/error") {
                return apiError(422, u"422"_s, u"Validation failed"_s,
                                {{u"name"_s, QJsonArray{u"Name is required."_s}}});
            }
            if (request.path == "/api/server-error") {
                return LocalHttpServer::Response{500, {{"Content-Type", "text/plain"}}, "boom"};
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        DesktopApi api(controller.get());
        QVERIFY(api.isReady());
        QVERIFY(api.isAuthenticated());
        QSignalSpy responses(&api, &DesktopApi::responseReady);

        const int echoId = api.getWithQuery(
            u"/api/echo"_s,
            QVariantMap{{u"page"_s, 2}, {u"tag"_s, QVariantList{u"a"_s, u"b"_s}}, {u"flag"_s, true}},
            QJSValue());
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 1, 5000);
        QCOMPARE(responses.at(0).at(0).toInt(), echoId);
        QVariantMap map = lastResponse(responses);
        QVERIFY(map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 200);
        QCOMPARE(map.value(u"error"_s).toString(), QString());
        const auto data = map.value(u"data"_s).toMap().value(u"data"_s).toMap();
        QCOMPARE(data.value(u"path"_s).toString(), u"/api/echo"_s);
        const QUrl echoUrl(QStringLiteral("http://local") + data.value(u"target"_s).toString());
        const QUrlQuery query(echoUrl);
        QCOMPARE(query.queryItemValue(u"page"_s), u"2"_s);
        QCOMPARE(query.allQueryItemValues(u"tag"_s), QStringList({u"a"_s, u"b"_s}));
        QCOMPARE(query.queryItemValue(u"flag"_s), u"true"_s);
        const auto &echoRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(echoRequest.headers.value("authorization")), u"DPoP access-api"_s);
        const QJsonObject echoClaims = proofClaims(echoRequest);
        QCOMPARE(echoClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-api"_s));
        QCOMPARE(echoClaims.value(u"nonce"_s).toString(), u"api-nonce"_s);
        QCOMPARE(echoClaims.value(u"htu"_s).toString(), server.baseUrl().toString() + u"/api/echo"_s);

        int start = responses.count();
        api.post(u"/api/items"_s,
                 QVariantMap{{u"name"_s, u"Song"_s}, {u"nested"_s, QVariantMap{{u"a"_s, 1}}}},
                 QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 201);
        const auto &postRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(postRequest.method), u"POST"_s);
        QCOMPARE(QString::fromUtf8(postRequest.headers.value("content-type")), u"application/json"_s);
        const QJsonObject postBody = bodyOf(postRequest);
        QCOMPARE(postBody.value(u"name"_s).toString(), u"Song"_s);
        QCOMPARE(postBody.value(u"nested"_s).toObject().value(u"a"_s).toInt(), 1);

        start = responses.count();
        api.put(u"/api/items/abc"_s, QVariantMap{{u"name"_s, u"Renamed"_s}}, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(map.value(u"ok"_s).toBool());
        QCOMPARE(QString::fromUtf8(server.requests().last().method), u"PUT"_s);
        QCOMPARE(bodyOf(server.requests().last()).value(u"name"_s).toString(), u"Renamed"_s);

        start = responses.count();
        api.patch(u"/api/items/abc"_s, QVariantMap{{u"name"_s, u"Patched"_s}}, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        QCOMPARE(QString::fromUtf8(server.requests().last().method), u"PATCH"_s);
        QVERIFY(lastResponse(responses).value(u"ok"_s).toBool());

        start = responses.count();
        api.remove(u"/api/items/abc"_s, {}, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 204);
        QCOMPARE(QString::fromUtf8(server.requests().last().method), u"DELETE"_s);

        start = responses.count();
        api.request(u"get"_s, u"/api/error"_s, {}, {{u"q"_s, u"1"_s}}, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(!map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 422);
        QVERIFY(map.value(u"error"_s).toString().contains(u"Name is required."_s));
        QCOMPARE(map.value(u"errorCode"_s).toString(), u"422"_s);

        start = responses.count();
        api.get(u"/api/server-error"_s, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(!map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 500);
        QVERIFY(!map.value(u"error"_s).toString().isEmpty());

        // A transport failure reports status 0 and a readable error.
        const QUrl originalBase = controller->apiClient()->baseUrl();
        controller->apiClient()->setBaseUrl(QUrl(u"http://127.0.0.1:1"_s));
        start = responses.count();
        api.get(u"/api/echo"_s, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > start, 5000);
        map = lastResponse(responses);
        QVERIFY(!map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 0);
        QVERIFY(map.value(u"error"_s).toString().contains(u"cannot be reached"_s));
        QVERIFY(map.value(u"networkError"_s).toInt() != 0);
        controller->apiClient()->setBaseUrl(originalBase);
    }

    void uploadPostsMultipartFile()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        server.setHandler([user](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-upload"_s, u"refresh-upload"_s, user),
                                    {{"DPoP-Nonce", "upload-nonce"}});
            }
            if (request.path == "/api/movies/movie-1/artwork/poster" && request.method == "POST") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"publicId"_s, u"img-1"_s},
                    {u"url"_s, u"/api/images/img-1/file"_s},
                    {u"size"_s, 12},
                    {u"width"_s, 4},
                    {u"height"_s, 6}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        DesktopApi api(controller.get());
        QSignalSpy responses(&api, &DesktopApi::responseReady);

        const QString imagePath = fixture.directory.filePath(u"poster.png"_s);
        QFile image(imagePath);
        QVERIFY(image.open(QIODevice::WriteOnly));
        QCOMPARE(image.write(QByteArrayLiteral("\x89PNG\r\n\x1a\nfake")), 12);
        image.close();

        api.upload(u"/api/movies/movie-1/artwork/poster"_s, u"image"_s, QUrl::fromLocalFile(imagePath), QJSValue());
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 1, 5000);
        const QVariantMap map = lastResponse(responses);
        QVERIFY(map.value(u"ok"_s).toBool());
        QCOMPARE(map.value(u"status"_s).toInt(), 200);

        const auto &request = server.requests().last();
        QCOMPARE(QString::fromUtf8(request.method), u"POST"_s);
        const QByteArray contentType = request.headers.value("content-type");
        QVERIFY(contentType.startsWith("multipart/form-data; boundary=----BaanderBoundary"));
        const QByteArray boundary = contentType.mid(contentType.indexOf("boundary=") + 9);
        QVERIFY(request.body.contains("Content-Disposition: form-data; name=\"image\"; filename=\"poster.png\""));
        QVERIFY(request.body.contains("Content-Type: image/png"));
        QVERIFY(request.body.contains(QByteArrayLiteral("\x89PNG\r\n\x1a\nfake")));
        QVERIFY(request.body.endsWith("\r\n--" + boundary + "--\r\n"));

        const int requestCount = server.requests().size();
        api.upload(u"/api/movies/movie-1/artwork/poster"_s, u"image"_s,
                   QUrl::fromLocalFile(fixture.directory.filePath(u"missing.png"_s)), QJSValue());
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 2, 5000);
        const QVariantMap failed = lastResponse(responses);
        QVERIFY(!failed.value(u"ok"_s).toBool());
        QCOMPARE(failed.value(u"errorCode"_s).toString(), u"file_unreadable"_s);
        QCOMPARE(server.requests().size(), requestCount);
    }

    void uploadRefusesAnImageTheServerWouldRefuse_data()
    {
        QTest::addColumn<QString>("name");
        QTest::addColumn<qint64>("size");
        QTest::addColumn<QString>("errorCode");
        QTest::addColumn<QString>("error");
        QTest::newRow("11 MB") << u"cover.png"_s << qint64(11 * 1024 * 1024) << u"image_too_large"_s
                               << u"The image must be 10 MB or smaller."_s;
        QTest::newRow("GIF") << u"cover.gif"_s << qint64(12) << u"image_type_unsupported"_s
                             << u"Only JPEG, PNG and WebP images are supported."_s;
    }

    void uploadRefusesAnImageTheServerWouldRefuse()
    {
        QFETCH(QString, name);
        QFETCH(qint64, size);
        QFETCH(QString, errorCode);
        QFETCH(QString, error);
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        server.setHandler([user](const LocalHttpServer::Request &) {
            return jsonResponse(200, authResponse(u"access-upload"_s, u"refresh-upload"_s, user),
                                {{"DPoP-Nonce", "upload-nonce"}});
        });
        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        DesktopApi api(controller.get());
        QSignalSpy responses(&api, &DesktopApi::responseReady);

        QFile image(fixture.directory.filePath(name));
        QVERIFY(image.open(QIODevice::WriteOnly));
        QVERIFY(image.resize(size));
        image.close();

        const int requestCount = server.requests().size();
        api.upload(u"/api/albums/album-1/cover"_s, u"cover"_s, QUrl::fromLocalFile(image.fileName()), QJSValue());
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 1, 5000);
        const QVariantMap refused = lastResponse(responses);
        QVERIFY(!refused.value(u"ok"_s).toBool());
        QCOMPARE(refused.value(u"errorCode"_s).toString(), errorCode);
        QCOMPARE(refused.value(u"error"_s).toString(), error);
        QCOMPARE(server.requests().size(), requestCount);
    }

    void refreshOn401AndResetAfterLogout()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        auto refreshCalls = std::make_shared<int>(0);
        auto dataCalls = std::make_shared<int>(0);

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-old"_s, u"refresh-old"_s, user),
                                    {{"DPoP-Nonce", "login-nonce"}});
            }
            if (request.path == "/api/auth/refresh") {
                ++(*refreshCalls);
                return jsonResponse(200, QJsonObject{{u"data"_s, tokenObject(u"access-new"_s, u"refresh-new"_s)}},
                                    {{"DPoP-Nonce", "refresh-nonce"}});
            }
            if (request.path == "/api/data") {
                ++(*dataCalls);
                if (QString::fromUtf8(request.headers.value("authorization")) == u"DPoP access-old"_s) {
                    return apiError(401, u"401"_s, u"The token expired."_s);
                }
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"value"_s, 7}}}});
            }
            if (request.path == "/api/auth/logout") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Token revoked."_s}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        DesktopApi api(controller.get());
        QSignalSpy responses(&api, &DesktopApi::responseReady);
        QSignalSpy resets(&api, &DesktopApi::resetOccurred);
        QSignalSpy sessionChanges(&api, &DesktopApi::sessionChanged);

        // Two requests that hit the expired access token share one refresh and both retry.
        api.get(u"/api/data"_s, QJSValue());
        api.get(u"/api/data"_s, QJSValue());
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 2, 5000);
        for (int i = 0; i < 2; ++i) {
            const QVariantMap map = responses.at(i).at(1).toMap();
            QVERIFY2(map.value(u"ok"_s).toBool(), qPrintable(map.value(u"error"_s).toString()));
            QCOMPARE(map.value(u"status"_s).toInt(), 200);
            QCOMPARE(map.value(u"data"_s).toMap().value(u"data"_s).toMap().value(u"value"_s).toInt(), 7);
        }
        QCOMPARE(*refreshCalls, 1);
        QCOMPARE(*dataCalls, 4);
        QCOMPARE(resets.count(), 0);

        LocalHttpServer::Request refreshRequest;
        for (const auto &request : server.requests()) {
            if (request.path == "/api/auth/refresh") refreshRequest = request;
        }
        QCOMPARE(QString::fromUtf8(refreshRequest.path), u"/api/auth/refresh"_s);
        QCOMPARE(bodyOf(refreshRequest).value(u"refreshToken"_s).toString(), u"refresh-old"_s);
        QVERIFY(!refreshRequest.headers.contains("authorization"));
        QCOMPARE(proofClaims(refreshRequest).value(u"nonce"_s).toString(), u"login-nonce"_s);
        QVERIFY(!proofClaims(refreshRequest).contains(u"ath"_s));
        const auto &retried = server.requests().last();
        QCOMPARE(QString::fromUtf8(retried.headers.value("authorization")), u"DPoP access-new"_s);
        QCOMPARE(proofClaims(retried).value(u"nonce"_s).toString(), u"refresh-nonce"_s);

        DesktopPersistedSession saved;
        QVERIFY(controller->authStore().load(saved));
        QCOMPARE(saved.tokens.accessToken, u"access-new"_s);
        QCOMPARE(saved.tokens.refreshToken, u"refresh-new"_s);

        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        const int opStart = ops.count();
        controller->logout();
        QVERIFY(waitOperation(ops, opStart, u"logout"_s));
        QVERIFY(!controller->isAuthenticated());
        QVERIFY(!api.isReady());
        QVERIFY(resets.count() >= 1);
        QVERIFY(sessionChanges.count() >= 1);

        const int responseStart = responses.count();
        api.get(u"/api/data"_s, QJSValue());
        QTRY_VERIFY_WITH_TIMEOUT(responses.count() > responseStart, 5000);
        const QVariantMap failure = lastResponse(responses);
        QVERIFY(!failure.value(u"ok"_s).toBool());
        QCOMPARE(failure.value(u"status"_s).toInt(), 0);
        QVERIFY(failure.value(u"error"_s).toString().contains(u"not signed in"_s));
    }

    void theServerIsProbedWithoutAnAccount()
    {
        Fixture fixture;
        auto server = std::make_unique<LocalHttpServer>();
        server->setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(200, QJsonObject{{u"status"_s, u"ok"_s}});
        });
        fixture.setServerUrl(server->baseUrl().toString());
        auto controller = fixture.controller();
        DesktopApi api(controller.get());
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"desktopApi"_s, &api);
        QQmlComponent component(&engine);
        component.setData(QByteArrayLiteral(R"(
            import QtQml
            QtObject {
                property list<bool> answers: []
                function probe() { desktopApi.probeServer(live => answers.push(live)); }
            }
        )"), QUrl(u"qrc:/test/desktopApiProbe.qml"_s));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        std::unique_ptr<QObject> object(component.create());
        const auto answers = [&object] { return object->property("answers").value<QList<bool>>(); };

        QVERIFY(QMetaObject::invokeMethod(object.get(), "probe"));
        QTRY_COMPARE(answers(), QList<bool>{true});
        QCOMPARE(server->requests().size(), 1);
        QCOMPARE(server->requests().first().path, "/live");
        server.reset();
        QVERIFY(QMetaObject::invokeMethod(object.get(), "probe"));
        QTRY_COMPARE(answers(), (QList<bool>{true, false}));
    }

    void qmlCallbackReceivesResponse()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();

        server.setHandler([user](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-qml"_s, u"refresh-qml"_s, user));
            }
            if (request.path == "/api/echo") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"answer"_s, 42}}}});
            }
            if (request.path == "/api/list") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{1, 2, 3}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        DesktopApi api(controller.get());
        QSignalSpy responses(&api, &DesktopApi::responseReady);

        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"desktopAuth"_s, controller.get());
        engine.rootContext()->setContextProperty(u"desktopApi"_s, &api);
        QQmlComponent component(&engine);
        component.setData(QByteArrayLiteral(R"(
            import QtQml
            QtObject {
                property bool called: false
                property bool arrayOk: false
                property var answer: null
                function fireWithoutCallback() { desktopApi.get("/api/echo"); }
                function fetchList() {
                    desktopApi.get("/api/list", function(response) {
                        arrayOk = response.ok === true && Array.isArray(response.data.data)
                            && response.data.data.length === 3;
                    });
                }
                function loginShort() { desktopAuth.login("alice@baander.test", "secret123"); }
                Component.onCompleted: desktopApi.get("/api/echo", function(response) {
                    answer = response;
                    called = true;
                })
            }
        )"), QUrl(u"qrc:/test/desktopApiCallback.qml"_s));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        std::unique_ptr<QObject> object(component.create());
        QVERIFY2(object != nullptr, qPrintable(component.errorString()));
        QTRY_VERIFY_WITH_TIMEOUT(object->property("called").toBool(), 5000);
        QCOMPARE(responses.count(), 1);
        const QVariantMap answer = object->property("answer").toMap();
        QVERIFY(answer.value(u"ok"_s).toBool());
        QCOMPARE(answer.value(u"status"_s).toInt(), 200);
        QCOMPARE(answer.value(u"data"_s).toMap().value(u"data"_s).toMap().value(u"answer"_s).toInt(), 42);

        // API arrays arrive as native JS arrays so Array.isArray holds in QML screens.
        QVERIFY(QMetaObject::invokeMethod(object.get(), "fetchList"));
        QTRY_VERIFY_WITH_TIMEOUT(object->property("arrayOk").toBool(), 5000);

        // Omitting the callback still emits responseReady from a QML call.
        QVERIFY(QMetaObject::invokeMethod(object.get(), "fireWithoutCallback"));
        QTRY_COMPARE_WITH_TIMEOUT(responses.count(), 3, 5000);
        QVERIFY(responses.at(2).at(1).toMap().value(u"ok"_s).toBool());

        // Optional login arguments (totpCode and honeypot) default when called from QML.
        const int loginRequests = [&] {
            int count = 0;
            for (const auto &request : server.requests()) {
                if (request.path == "/api/auth/login") ++count;
            }
            return count;
        }();
        QVERIFY(QMetaObject::invokeMethod(object.get(), "loginShort"));
        QTRY_VERIFY_WITH_TIMEOUT(controller->isAuthenticated() && !controller->isLoading(), 5000);
        int afterLogin = 0;
        for (const auto &request : server.requests()) {
            if (request.path == "/api/auth/login") ++afterLogin;
        }
        QCOMPARE(afterLogin, loginRequests + 1);
    }
};

QTEST_MAIN(DesktopApiTest)
#include "tst_desktop_api.moc"
