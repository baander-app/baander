#include "core/bridge/convert.h"
#include "core/bridge/qt_http.h"

#include "local_http_server.h"

#include <QNetworkAccessManager>
#include <QTcpServer>
#include <QTcpSocket>
#include <QTest>

#include <chrono>
#include <functional>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::core;
using namespace std::chrono_literals;

namespace {

/** Answers each connection with the same bytes and leaves it open. */
class RawServer : public QTcpServer
{
public:
    explicit RawServer(QByteArray answer)
    {
        if (!listen(QHostAddress::LocalHost)) qFatal("Could not listen on a local port.");
        connect(this, &QTcpServer::newConnection, this, [this, answer] {
            socket = nextPendingConnection();
            connect(socket, &QTcpSocket::readyRead, socket, [this, answer] {
                if (socket->readAll().contains("\r\n\r\n")) socket->write(answer);
            });
            connect(socket, &QTcpSocket::disconnected, this, [this] { closed = true; });
        });
    }

    QUrl url() const { return QUrl(u"http://127.0.0.1:%1/a"_s.arg(serverPort())); }

    QTcpSocket *socket = nullptr;
    bool closed = false;
};

class Collected final : public QtHttpSink
{
public:
    void write(const QByteArray &written) override
    {
        bytes += written;
        if (onWrite) onWrite();
    }

    QByteArray bytes;
    std::function<void()> onWrite;
};

/** Keeps each block until the test says that it is stored. */
class Slow final : public QtHttpBlockSink
{
public:
    void write(const QByteArray &block, std::function<void(bool)> done) override
    {
        sizes.append(block.size());
        bytes += block;
        stored = std::move(done);
    }

    QByteArray bytes;
    QList<qsizetype> sizes;
    std::function<void(bool)> stored;
};

/** One request and what its handlers were told. */
struct Asked
{
    void start(QtHttp &http, client::HttpRequest request)
    {
        call = http.start(std::move(request), {
            .head = [this](const client::HttpHead &answered) {
                ++heads;
                head = answered;
                if (onHead) onHead();
            },
            .stored = [this](std::size_t bytes) { stored += bytes; },
            .done = [this](client::HttpResult answered) {
                ++results;
                result = std::move(answered);
                if (onDone) onDone();
            },
        });
    }

    std::unique_ptr<client::HttpCall> call;
    std::function<void()> onHead;
    std::function<void()> onDone;
    int heads = 0;
    int results = 0;
    std::size_t stored = 0;
    client::HttpHead head;
    client::HttpResult result;
};

client::HttpRequest requestTo(const QUrl &url)
{
    client::HttpRequest request;
    request.url = *urlToCore(url);
    return request;
}

} // namespace

class QtHttpTest : public QObject
{
    Q_OBJECT

private slots:
    void sendsARequestAndReportsItsAnswer()
    {
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{404, {{"X-Baander-Note", "gone"}}, "nothing here"};
        });
        client::HttpRequest request = requestTo(server.baseUrl().resolved(QUrl(u"/api/a?name=B%C3%A5nd"_s)));
        request.method = "PATCH";
        request.headers = {{"Content-Type", "application/json"}, {"X-Requested-With", "XMLHttpRequest"}};
        request.body = "{}";
        Asked asked;
        asked.start(http_, std::move(request));
        QCOMPARE(asked.results, 0);
        QTRY_COMPARE(asked.results, 1);
        QCOMPARE(server.requests().first().method, "PATCH");
        QCOMPARE(server.requests().first().target, "/api/a?name=B%C3%A5nd");
        QCOMPARE(server.requests().first().headers.value("content-type"), "application/json");
        QCOMPARE(server.requests().first().headers.value("x-requested-with"), "XMLHttpRequest");
        QCOMPARE(server.requests().first().body, "{}");
        // A refusal of the server is an answer and no error.
        QCOMPARE(asked.heads, 1);
        QCOMPARE(asked.head.status, 404);
        QCOMPARE(QByteArray::fromStdString(std::string(client::headerValue(asked.head.headers, "x-baander-note"))), "gone");
        QVERIFY(asked.result.error == client::HttpError::None);
        QCOMPARE(asked.result.body, "nothing here");
    }

    void aRedirectIsFollowedOnlyWhenTheRequestSaysSo()
    {
        LocalHttpServer target;
        target.setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, "moved"}; });
        LocalHttpServer server;
        server.setHandler([&target](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{307, {{"Location", target.baseUrl().toEncoded() + "/new"}}, "old"};
        });
        Asked asked;
        asked.start(http_, requestTo(server.baseUrl()));
        QTRY_COMPARE(asked.results, 1);
        QCOMPARE(asked.head.status, 307);
        QCOMPARE(target.requests().size(), 0);

        client::HttpRequest request = requestTo(server.baseUrl());
        request.followRedirects = true;
        Asked followed;
        followed.start(http_, std::move(request));
        QTRY_COMPARE(followed.results, 1);
        QCOMPARE(followed.heads, 1);
        QCOMPARE(followed.head.status, 200);
        QCOMPARE(followed.result.body, "moved");
        QCOMPARE(target.requests().size(), 1);
    }

    void aSilentServerTimesOut()
    {
        RawServer server({});
        client::HttpRequest request = requestTo(server.url());
        request.inactivityTimeout = 100ms;
        Asked asked;
        asked.start(http_, std::move(request));
        QTRY_COMPARE_WITH_TIMEOUT(asked.results, 1, 3000);
        QVERIFY(asked.result.error == client::HttpError::TimedOut);
        QCOMPARE(asked.heads, 0);
    }

    void nobodyListeningIsUnreachable()
    {
        Asked asked;
        asked.start(http_, requestTo(QUrl(u"http://127.0.0.1:1/"_s)));
        QTRY_COMPARE(asked.results, 1);
        QVERIFY(asked.result.error == client::HttpError::Unreachable);
        QCOMPARE(asked.result.detail, "Connection refused");
        QCOMPARE(asked.heads, 0);
    }

    void aConnectionThatEndsInsideTheBodyIsAnError()
    {
        RawServer server("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\npart");
        Asked asked;
        asked.onHead = [&] { server.socket->disconnectFromHost(); };
        asked.start(http_, requestTo(server.url()));
        QTRY_COMPARE(asked.results, 1);
        QCOMPARE(asked.head.status, 200);
        QVERIFY(asked.result.error == client::HttpError::Interrupted);
    }

    void aBodyOverItsLimitEndsTheRequest()
    {
        RawServer server("HTTP/1.1 200 OK\r\nContent-Length: 1000000\r\n\r\n" + QByteArray(2000, 'x'));
        client::HttpRequest request = requestTo(server.url());
        request.maximumBody = 1000;
        Asked asked;
        asked.start(http_, std::move(request));
        QTRY_COMPARE(asked.results, 1);
        QVERIFY(asked.result.error == client::HttpError::TooLarge);
        QVERIFY(asked.result.body.empty());
        QTRY_VERIFY(server.closed);
    }

    void aSinkGetsNothingBeforeTheBodyHasAPlace()
    {
        const QByteArray track(300'000, 't');
        LocalHttpServer server;
        server.setHandler([&track](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, track}; });
        const auto sink = std::make_shared<Collected>();
        client::HttpRequest request = requestTo(server.baseUrl());
        request.sink = sink;
        Asked asked;
        asked.start(http_, std::move(request));
        QTRY_COMPARE(asked.heads, 1);
        QTest::qWait(50);
        QCOMPARE(sink->bytes.size(), 0);
        QCOMPARE(asked.results, 0);
        asked.call->receive(client::HttpBody::Sink);
        QTRY_COMPARE(asked.results, 1);
        QCOMPARE(sink->bytes, track);
        QCOMPARE(asked.stored, std::size_t(300'000));
        QVERIFY(asked.result.body.empty());

        client::HttpRequest refused = requestTo(server.baseUrl());
        const auto unused = std::make_shared<Collected>();
        refused.sink = unused;
        Asked whole;
        whole.onHead = [&] { whole.call->receive(client::HttpBody::Memory); };
        whole.start(http_, std::move(refused));
        QTRY_COMPARE(whole.results, 1);
        QCOMPARE(whole.result.body.size(), std::size_t(300'000));
        QCOMPARE(unused->bytes.size(), 0);
    }

    void aBlockSinkGetsTheNextBlockWhenItHasStoredTheLast()
    {
        const QByteArray film(5 * kHttpBlockBytes / 2, 'f');
        LocalHttpServer server;
        server.setHandler([&film](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, film}; });
        const auto sink = std::make_shared<Slow>();
        client::HttpRequest request = requestTo(server.baseUrl());
        request.sink = sink;
        Asked asked;
        asked.onHead = [&] { asked.call->receive(client::HttpBody::Sink); };
        asked.start(http_, std::move(request));
        for (qsizetype blocks = 1; sink->bytes.size() < film.size(); ++blocks) {
            if (blocks > 1) std::exchange(sink->stored, nullptr)(true);
            QTRY_VERIFY(sink->stored);
            QTest::qWait(20);
            QCOMPARE(sink->sizes.size(), blocks);
            QVERIFY(sink->sizes.last() <= kHttpBlockBytes);
            QCOMPARE(asked.results, 0);
        }
        std::exchange(sink->stored, nullptr)(true);
        QTRY_COMPARE(asked.results, 1);
        QVERIFY(asked.result.error == client::HttpError::None);
        QCOMPARE(sink->bytes, film);
        QCOMPARE(asked.stored, std::size_t(film.size()));
    }

    void aBlockThatIsNotStoredEndsTheRequest()
    {
        RawServer server("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\npart");
        const auto sink = std::make_shared<Slow>();
        client::HttpRequest request = requestTo(server.url());
        request.sink = sink;
        Asked asked;
        asked.onHead = [&] { asked.call->receive(client::HttpBody::Sink); };
        asked.start(http_, std::move(request));
        QTRY_VERIFY(sink->stored);
        sink->stored(false);
        QCOMPARE(asked.results, 1);
        QVERIFY(asked.result.error == client::HttpError::NotStored);
        QCOMPARE(asked.stored, std::size_t(0));
        QTRY_VERIFY(server.closed);
    }

    void aCallThatEndsDuringABlockIsNotAnswered()
    {
        RawServer server("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nbody");
        const auto sink = std::make_shared<Slow>();
        client::HttpRequest request = requestTo(server.url());
        request.sink = sink;
        Asked asked;
        asked.onHead = [&] { asked.call->receive(client::HttpBody::Sink); };
        asked.start(http_, std::move(request));
        QTRY_VERIFY(sink->stored);
        asked.call.reset();
        sink->stored(true);
        QTest::qWait(20);
        sink->stored(true);
        QCOMPARE(asked.stored, std::size_t(0));
        QCOMPARE(asked.results, 0);
    }

    void aRefusalForABlockSinkArrivesWhole()
    {
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{403, {}, QByteArray(3 * kHttpBlockBytes, 'r')};
        });
        client::HttpRequest request = requestTo(server.baseUrl());
        request.sink = std::make_shared<Slow>();
        Asked asked;
        asked.onHead = [&] { asked.call->receive(client::HttpBody::Memory); };
        asked.start(http_, std::move(request));
        QTRY_COMPARE(asked.results, 1);
        QCOMPARE(asked.result.body.size(), std::size_t(3 * kHttpBlockBytes));
    }

    void aHandlerMayDestroyItsCall()
    {
        RawServer unfinished("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\npart");
        Asked atHead;
        atHead.onHead = [&] { atHead.call.reset(); };
        atHead.start(http_, requestTo(unfinished.url()));
        QTRY_COMPARE(atHead.heads, 1);
        QTRY_VERIFY(unfinished.closed);
        QCOMPARE(atHead.results, 0);

        RawServer more("HTTP/1.1 200 OK\r\nContent-Length: 1000\r\n\r\npart");
        Asked inBody;
        const auto sink = std::make_shared<Collected>();
        sink->onWrite = [&] { inBody.call.reset(); };
        inBody.onHead = [&] { inBody.call->receive(client::HttpBody::Sink); };
        client::HttpRequest streamed = requestTo(more.url());
        streamed.sink = sink;
        inBody.start(http_, std::move(streamed));
        QTRY_VERIFY(more.closed);
        QCOMPARE(sink->bytes, "part");
        QCOMPARE(inBody.results, 0);

        RawServer server("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nbody");
        Asked atEnd;
        atEnd.onDone = [&] { atEnd.call.reset(); };
        atEnd.start(http_, requestTo(server.url()));
        QTRY_COMPARE(atEnd.results, 1);
        QCOMPARE(atEnd.result.body, "body");
        QTest::qWait(20);
        QCOMPARE(atEnd.results, 1);
    }

    void aDestroyedCallIsNotAnswered()
    {
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, "late"}; });
        Asked asked;
        asked.start(http_, requestTo(server.baseUrl()));
        asked.call.reset();
        QTest::qWait(50);
        QCOMPARE(asked.heads, 0);
        QCOMPARE(asked.results, 0);
    }

private:
    QNetworkAccessManager manager_;
    QtHttp http_{&manager_};
};

QTEST_GUILESS_MAIN(QtHttpTest)
#include "tst_qt_http.moc"
