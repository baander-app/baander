#include "playback/viewing_progress.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

class ViewingProgressTest : public QObject
{
    Q_OBJECT

private slots:
    void reportsOnPauseSeekAndEndInOrder()
    {
        QDateTime now = QDateTime::fromString(u"2026-12-18T12:00:00.000Z"_s, Qt::ISODateWithMs);
        ViewingProgressReporter reporter;
        reporter.setClock([&] { return now; });
        QList<QJsonObject> queued;
        QList<QJsonObject> sent;
        connect(&reporter, &ViewingProgressReporter::reportQueued,
                [&](const QJsonObject &body) { queued.append(body); });
        reporter.setSender([&](const QString &, const QJsonObject &body,
                               std::function<void(bool, const QString &)> done) {
            sent.append(body);
            done(true, {});
        });
        reporter.configure(u"video-arrival"_s, u"episode"_s, u"episode-s1e1"_s, u"gen-1"_s);

        now = now.addMSecs(500);
        reporter.pause(12.5);
        now = now.addMSecs(500);
        reporter.seek(40);
        now = now.addMSecs(500);
        reporter.ended(120);

        QTRY_COMPARE(sent.size(), 3);
        QCOMPARE(queued.size(), 3);
        QCOMPARE(sent.at(0).value(u"action"_s).toString(), u"pause"_s);
        QCOMPARE(sent.at(1).value(u"action"_s).toString(), u"seek"_s);
        QCOMPARE(sent.at(2).value(u"action"_s).toString(), u"end"_s);
        QCOMPARE(sent.at(0).value(u"positionSeconds"_s).toDouble(), 12.5);
        QCOMPARE(sent.at(1).value(u"positionSeconds"_s).toDouble(), 40.0);
        QCOMPARE(sent.at(2).value(u"positionSeconds"_s).toDouble(), 120.0);
        QCOMPARE(sent.at(0).value(u"sourceGeneration"_s).toString(), u"gen-1"_s);
        const QDateTime first = QDateTime::fromString(sent.at(0).value(u"reportedAt"_s).toString(),
                                                      Qt::ISODateWithMs);
        const QDateTime second = QDateTime::fromString(sent.at(1).value(u"reportedAt"_s).toString(),
                                                       Qt::ISODateWithMs);
        const QDateTime third = QDateTime::fromString(sent.at(2).value(u"reportedAt"_s).toString(),
                                                      Qt::ISODateWithMs);
        QVERIFY(first.isValid());
        QVERIFY(second > first);
        QVERIFY(third > second);
        QCOMPARE(first.toUTC().toString(Qt::ISODateWithMs).endsWith(u"Z"_s), true);
    }

    void postsThroughTheAuthenticatedApiClient()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore keys(directory.filePath(u"keys"_s));
        const auto key = keys.create(u"key-a"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/activity/videos/video-arrival/progress") {
                return LocalHttpServer::Response{
                    200,
                    {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
                    QByteArrayLiteral("{\"data\":{\"recorded\":true}}"),
                };
            }
            return LocalHttpServer::Response{404, {}, QByteArrayLiteral("{}")};
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        ViewingProgressReporter reporter;
        reporter.setClock([] { return QDateTime::fromString(u"2026-12-18T12:00:00.000Z"_s, Qt::ISODateWithMs); });
        reporter.configure(u"video-arrival"_s, u"movie"_s, u"movie-arrival"_s, QString(), &api);
        reporter.pause(12);
        QTRY_COMPARE_WITH_TIMEOUT(reporter.pendingCount(), 0, 5000);
        QCOMPARE(server.requests().size(), 1);
        const QJsonObject body = QJsonDocument::fromJson(server.requests().first().body).object();
        QCOMPARE(body.value(u"titleKind"_s).toString(), u"movie"_s);
        QCOMPARE(body.value(u"titleId"_s).toString(), u"movie-arrival"_s);
        QCOMPARE(body.value(u"positionSeconds"_s).toDouble(), 12.0);
        QCOMPARE(body.value(u"action"_s).toString(), u"pause"_s);
        QVERIFY(QDateTime::fromString(body.value(u"reportedAt"_s).toString(), Qt::ISODateWithMs).isValid());
    }
};

QTEST_GUILESS_MAIN(ViewingProgressTest)
#include "tst_viewing_progress.moc"
