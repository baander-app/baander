#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"

#include <QDeadlineTimer>
#include <QElapsedTimer>
#include <QFile>
#include <QHostAddress>
#include <QTcpServer>
#include <QTcpSocket>
#include <QTemporaryDir>
#include <QTest>
#include <QThread>
#include <QTimer>

#include <algorithm>
#include <atomic>
#include <chrono>
#include <memory>
#include <utility>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

struct SparseY4m
{
    QString path;
    qint64 headerSize = 0;
    qint64 frameSize = 0;
    qint64 totalSize = 0;
};

bool createSparseY4m(const QString &path, int width, int height, int fps, int frames, SparseY4m *out)
{
    QFile file(path);
    if (!file.open(QIODevice::WriteOnly | QIODevice::Truncate)) return false;
    const QByteArray header = QStringLiteral("YUV4MPEG2 W%1 H%2 F%3:1 Ip A1:1 C420jpeg\n")
                                  .arg(width)
                                  .arg(height)
                                  .arg(fps)
                                  .toUtf8();
    const qint64 payload = static_cast<qint64>(width) * height * 3 / 2;
    const qint64 stride = payload + 6;
    const qint64 total = header.size() + static_cast<qint64>(frames) * stride;
    // The pictures stay a hole, which reads as zeroes.
    if (!file.resize(total) || file.write(header) != header.size()) return false;
    for (int i = 0; i < frames; ++i) {
        if (!file.seek(header.size() + static_cast<qint64>(i) * stride) || file.write("FRAME\n") != 6) return false;
    }
    if (!file.flush()) return false;
    out->path = path;
    out->headerSize = header.size();
    out->frameSize = payload;
    out->totalSize = total;
    return true;
}

/**
 * Serves a sparse y4m over HTTP with Range support from a thread of its own. Once the server has
 * sent `stallAfterBytes`, it stops sending for `stallDuration` while mpv plays from its demuxer buffer.
 */
class StallingHttpServer
{
public:
    StallingHttpServer(QString path, qint64 totalSize, qint64 stallAfterBytes, std::chrono::milliseconds stallDuration)
        : path_(std::move(path))
        , totalSize_(totalSize)
        , stallAfterBytes_(stallAfterBytes)
        , stallDuration_(stallDuration)
    {
    }

    ~StallingHttpServer() { stop(); }

    bool start()
    {
        thread_.start();
        server_.moveToThread(&thread_);
        bool listening = false;
        QMetaObject::invokeMethod(&server_, [this, &listening] {
            QObject::connect(&server_, &QTcpServer::newConnection, &server_, [this] {
                while (QTcpSocket *socket = server_.nextPendingConnection()) accept(socket);
            });
            listening = server_.listen(QHostAddress::LocalHost, 0);
            port_ = server_.serverPort();
        }, Qt::BlockingQueuedConnection);
        return listening;
    }

    void stop()
    {
        if (!thread_.isRunning()) return;
        QMetaObject::invokeMethod(&server_, [this] {
            server_.close();
            for (QTcpSocket *socket : server_.findChildren<QTcpSocket *>()) delete socket;
            server_.moveToThread(nullptr);
        }, Qt::BlockingQueuedConnection);
        thread_.quit();
        thread_.wait();
    }

    QString url() const
    {
        return QStringLiteral("http://127.0.0.1:%1/media.y4m?exp=4102444800&sig=stall").arg(port_);
    }

    bool stallStarted() const { return stallStarted_.load(); }
    qint64 bytesSent() const { return bytesSent_.load(); }

private:
    struct Answer
    {
        QFile file;
        qint64 offset = 0;
        /** One past the last byte. */
        qint64 end = 0;
    };

    void accept(QTcpSocket *socket)
    {
        QObject::connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
        QObject::connect(socket, &QTcpSocket::readyRead, socket, [this, socket, request = QByteArray()]() mutable {
            request += socket->readAll();
            if (!request.contains("\r\n\r\n")) return;
            answer(socket, std::exchange(request, {}));
        });
    }

    void answer(QTcpSocket *socket, const QByteArray &request)
    {
        const QList<QByteArray> lines = request.left(request.indexOf("\r\n\r\n")).split('\n');
        auto body = std::make_shared<Answer>();
        body->end = totalSize_;
        bool partial = false;
        for (const QByteArray &line : lines.sliced(1)) {
            if (!line.toLower().startsWith("range: bytes=")) continue;
            const QList<QByteArray> range = line.mid(13).trimmed().split('-');
            partial = true;
            body->offset = qBound<qint64>(0, range.value(0).toLongLong(), totalSize_);
            if (!range.value(1).isEmpty()) body->end = qBound(body->offset, range.at(1).toLongLong() + 1, totalSize_);
        }
        QByteArray headers = partial ? "HTTP/1.1 206 Partial Content\r\n" : "HTTP/1.1 200 OK\r\n";
        headers += "Content-Type: application/octet-stream\r\nAccept-Ranges: bytes\r\n";
        if (partial) {
            headers += "Content-Range: bytes " + QByteArray::number(body->offset) + '-' + QByteArray::number(body->end - 1) + '/'
                + QByteArray::number(totalSize_) + "\r\n";
        }
        headers += "Content-Length: " + QByteArray::number(body->end - body->offset) + "\r\nConnection: close\r\n\r\n";
        socket->write(headers);
        body->file.setFileName(path_);
        if (lines.first().startsWith("HEAD") || !body->file.open(QIODevice::ReadOnly)) {
            socket->disconnectFromHost();
            return;
        }
        QObject::connect(socket, &QTcpSocket::bytesWritten, socket, [this, socket, body] { send(socket, *body); });
        send(socket, *body);
    }

    /** Hands the socket more once it has little left, and comes back after a stall. */
    void send(QTcpSocket *socket, Answer &body)
    {
        constexpr qint64 kBlock = 1024 * 1024;
        while (socket->bytesToWrite() < kBlock && body.offset < body.end) {
            if (const auto left = stallLeft(); left.count() > 0) {
                QTimer::singleShot(left, socket, [this, socket] { emit socket->bytesWritten(0); });
                return;
            }
            body.file.seek(body.offset);
            const QByteArray block = body.file.read(std::min(kBlock, body.end - body.offset));
            if (block.isEmpty()) break;
            socket->write(block);
            body.offset += block.size();
            bytesSent_.fetch_add(block.size());
        }
        if (body.offset >= body.end) socket->disconnectFromHost();
    }

    std::chrono::milliseconds stallLeft()
    {
        if (bytesSent_.load() < stallAfterBytes_) return {};
        if (!stallStarted_.exchange(true)) stall_.setRemainingTime(stallDuration_);
        return std::chrono::ceil<std::chrono::milliseconds>(stall_.remainingTimeAsDuration());
    }

    QString path_;
    quint16 port_ = 0;
    qint64 totalSize_ = 0;
    qint64 stallAfterBytes_ = 0;
    std::chrono::milliseconds stallDuration_;
    QDeadlineTimer stall_;
    std::atomic<bool> stallStarted_{false};
    std::atomic<qint64> bytesSent_{0};
    QTcpServer server_;
    QThread thread_;
};

} // namespace

class MpvResilienceTest : public QObject
{
    Q_OBJECT

private slots:
    void playsThroughSixtySecondStallOfSeventyMbpsSource()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        if (qEnvironmentVariableIsEmpty("BAANDER_QT_RUN_SLOW_MPV_TESTS")) {
            QSKIP("Set BAANDER_QT_RUN_SLOW_MPV_TESTS=1 to run the 60 second stall test.", SkipSingle);
        }
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const int width = 640;
        const int height = 384;
        const int fps = 24;
        const int frames = fps * 200; // 200 s at 640x384 yuv420p 24 fps is ~70.8 Mbps.
        SparseY4m media;
        QVERIFY(createSparseY4m(directory.filePath(u"seventy-mbps.y4m"_s), width, height, fps, frames, &media));
        const double bitrate = (static_cast<double>(media.frameSize + 6) * fps * 8.0) / 1'000'000.0;
        QVERIFY2(bitrate > 69.0 && bitrate < 72.0, qPrintable(QString::number(bitrate)));

        StallingHttpServer server(media.path, media.totalSize, 850'000'000LL, std::chrono::seconds(60));
        QVERIFY(server.start());

        QMap<QString, QString> options = buildVideoMpvOptions(detectOutputCapabilities());
        options.insert(u"vo"_s, u"null"_s);
        options.insert(u"ao"_s, u"null"_s);
        options.insert(u"config"_s, u"no"_s);
        options.insert(u"fullscreen"_s, u"no"_s);
        options.insert(u"hwdec"_s, u"no"_s);
        options.insert(u"cache"_s, u"yes"_s);
        options.insert(u"demuxer-max-bytes"_s, u"1073741824"_s);
        options.insert(u"demuxer-readahead-secs"_s, QStringLiteral("400"));
        options.insert(u"cache-pause"_s, u"no"_s);

        MpvPlayer player;
        int loaded = 0;
        connect(&player, &MediaBackend::fileLoaded, this, [&] { ++loaded; });
        QString error;
        QVERIFY2(player.initialize(options, &error), qPrintable(error));
        QVERIFY(player.load(server.url(), 0.0, false));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 10000);
        QElapsedTimer fillTimer;
        fillTimer.start();
        while (!server.stallStarted() && fillTimer.elapsed() < 30000) QTest::qWait(100);
        QVERIFY2(server.stallStarted(), qPrintable(QStringLiteral("server sent %1 bytes, position %2")
                                                       .arg(server.bytesSent())
                                                       .arg(player.position())));
        const double positionAtStall = player.position();

        QElapsedTimer timer;
        timer.start();
        double lastPosition = positionAtStall;
        double lastProgressMs = timer.elapsed();
        while (timer.elapsed() < 61'000) {
            QTest::qWait(250);
            const double position = player.position();
            if (position > lastPosition + 0.01) {
                lastPosition = position;
                lastProgressMs = timer.elapsed();
            }
            QVERIFY2(timer.elapsed() - lastProgressMs < 2000.0,
                     qPrintable(QStringLiteral("playback stalled at %1 s").arg(position)));
            QVERIFY2(!player.isPaused(), "playback paused during the outage");
        }
        QVERIFY2(lastPosition >= positionAtStall + 55.0,
                 qPrintable(QStringLiteral("position advanced only to %1 from %2")
                                .arg(lastPosition)
                                .arg(positionAtStall)));
        player.stop();
        server.stop();
    }
};

QTEST_GUILESS_MAIN(MpvResilienceTest)
#include "tst_mpv_resilience.moc"
