#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"

#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QSet>
#include <QTemporaryDir>
#include <QTest>

#include <atomic>
#include <chrono>
#include <cmath>
#include <mutex>
#include <thread>
#include <vector>

#include <arpa/inet.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <poll.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <unistd.h>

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
    const int fd = ::open(QFile::encodeName(path).constData(), O_CREAT | O_TRUNC | O_WRONLY, 0600);
    if (fd < 0) return false;
    const QByteArray header = QStringLiteral("YUV4MPEG2 W%1 H%2 F%3:1 Ip A1:1 C420jpeg\n")
                                  .arg(width)
                                  .arg(height)
                                  .arg(fps)
                                  .toUtf8();
    if (::pwrite(fd, header.constData(), header.size(), 0) != header.size()) {
        ::close(fd);
        return false;
    }
    const qint64 payload = static_cast<qint64>(width) * height * 3 / 2;
    const qint64 stride = payload + 6;
    for (int i = 0; i < frames; ++i) {
        const off_t offset = header.size() + static_cast<qint64>(i) * stride;
        if (::pwrite(fd, "FRAME\n", 6, offset) != 6) {
            ::close(fd);
            return false;
        }
    }
    const qint64 total = header.size() + static_cast<qint64>(frames) * stride;
    if (::ftruncate(fd, total) != 0) {
        ::close(fd);
        return false;
    }
    ::close(fd);
    out->path = path;
    out->headerSize = header.size();
    out->frameSize = payload;
    out->totalSize = total;
    return true;
}

/**
 * Serves a sparse y4m over HTTP with Range support from per-connection threads. Once the
 * server has sent `stallAfterBytes`, it stops sending for `stallDuration` while mpv plays
 * from its demuxer buffer.
 */
class StallingHttpServer
{
public:
    StallingHttpServer(const QString &path, qint64 totalSize, qint64 stallAfterBytes,
                       std::chrono::milliseconds stallDuration)
        : fd_(::open(QFile::encodeName(path).constData(), O_RDONLY))
        , totalSize_(totalSize)
        , stallAfterBytes_(stallAfterBytes)
        , stallDuration_(stallDuration)
    {
    }

    ~StallingHttpServer() { stop(); }

    bool start()
    {
        if (fd_ < 0) return false;
        listenFd_ = ::socket(AF_INET, SOCK_STREAM, 0);
        if (listenFd_ < 0) return false;
        int yes = 1;
        ::setsockopt(listenFd_, SOL_SOCKET, SO_REUSEADDR, &yes, sizeof(yes));
        sockaddr_in address{};
        address.sin_family = AF_INET;
        address.sin_port = 0;
        address.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
        if (::bind(listenFd_, reinterpret_cast<sockaddr *>(&address), sizeof(address)) != 0
            || ::listen(listenFd_, 16) != 0) {
            return false;
        }
        socklen_t length = sizeof(address);
        if (::getsockname(listenFd_, reinterpret_cast<sockaddr *>(&address), &length) != 0) return false;
        port_ = ntohs(address.sin_port);
        acceptThread_ = std::thread([this] { acceptLoop(); });
        return true;
    }

    void stop()
    {
        stop_.store(true);
        {
            std::lock_guard lock(clientsMutex_);
            for (const int client : clients_) ::shutdown(client, SHUT_RDWR);
        }
        if (listenFd_ >= 0) {
            ::shutdown(listenFd_, SHUT_RDWR);
            ::close(listenFd_);
            listenFd_ = -1;
        }
        if (acceptThread_.joinable()) acceptThread_.join();
        for (std::thread &worker : workers_) {
            if (worker.joinable()) worker.join();
        }
        workers_.clear();
        if (fd_ >= 0) {
            ::close(fd_);
            fd_ = -1;
        }
    }

    QString url() const
    {
        return QStringLiteral("http://127.0.0.1:%1/media.y4m?exp=4102444800&sig=stall").arg(port_);
    }

    bool stallStarted() const { return stallStarted_.load(); }
    qint64 bytesSent() const { return bytesSent_.load(); }

private:
    void acceptLoop()
    {
        while (!stop_.load()) {
            pollfd pfd{};
            pfd.fd = listenFd_;
            pfd.events = POLLIN;
            const int ready = ::poll(&pfd, 1, 200);
            if (ready <= 0) continue;
            const int client = ::accept(listenFd_, nullptr, nullptr);
            if (client < 0) continue;
            workers_.emplace_back([this, client] {
                serve(client);
                {
                    std::lock_guard lock(clientsMutex_);
                    clients_.remove(client);
                }
                ::close(client);
            });
        }
    }

    bool writeAll(int socket, const char *data, qint64 size)
    {
        qint64 sent = 0;
        while (sent < size && !stop_.load()) {
            const ssize_t written = ::send(socket, data + sent, static_cast<size_t>(size - sent), MSG_NOSIGNAL);
            if (written < 0) {
                if (errno == EINTR) continue;
                return false;
            }
            if (written == 0) return false;
            sent += written;
        }
        return sent == size;
    }

    void waitOutStall()
    {
        if (!stallStarted_.exchange(true)) {
            stallDeadline_ = std::chrono::steady_clock::now() + stallDuration_;
        }
        while (!stop_.load() && !stallFinished_.load()) {
            if (std::chrono::steady_clock::now() >= stallDeadline_) {
                stallFinished_.store(true);
                break;
            }
            std::this_thread::sleep_for(std::chrono::milliseconds(20));
        }
    }

    void serve(int client)
    {
        {
            std::lock_guard lock(clientsMutex_);
            clients_.insert(client);
        }
        QByteArray request;
        char chunk[4096];
        while (!request.contains("\r\n\r\n") && !stop_.load()) {
            pollfd pfd{};
            pfd.fd = client;
            pfd.events = POLLIN;
            if (::poll(&pfd, 1, 200) <= 0) continue;
            const ssize_t read = ::recv(client, chunk, sizeof(chunk), 0);
            if (read <= 0) return;
            request.append(chunk, static_cast<int>(read));
        }
        if (request.isEmpty()) return;
        const QList<QByteArray> lines = request.left(request.indexOf("\r\n\r\n")).split('\n');
        const QList<QByteArray> requestLine = lines.value(0).trimmed().split(' ');
        const bool head = requestLine.value(0) == "HEAD";
        qint64 start = 0;
        qint64 end = totalSize_ - 1;
        bool partial = false;
        for (int i = 1; i < lines.size(); ++i) {
            const QByteArray line = lines.at(i).trimmed();
            if (line.toLower().startsWith("range: bytes=")) {
                const QByteArray range = line.mid(13);
                const QList<QByteArray> parts = range.split('-');
                bool ok = false;
                const qlonglong parsed = parts.value(0).toLongLong(&ok);
                if (ok) {
                    start = parsed;
                    partial = true;
                }
                if (parts.size() > 1 && !parts.at(1).isEmpty()) {
                    bool endOk = false;
                    const qlonglong parsedEnd = parts.at(1).toLongLong(&endOk);
                    if (endOk) end = parsedEnd;
                }
            }
        }
        start = qBound<qint64>(0, start, totalSize_);
        end = qBound<qint64>(start - 1, end, totalSize_ - 1);
        const qint64 length = end - start + 1;
        QByteArray headers = partial ? "HTTP/1.1 206 Partial Content\r\n" : "HTTP/1.1 200 OK\r\n";
        headers += "Content-Type: application/octet-stream\r\n";
        headers += "Accept-Ranges: bytes\r\n";
        if (partial) {
            headers += "Content-Range: bytes " + QByteArray::number(start) + '-'
                + QByteArray::number(end) + '/' + QByteArray::number(totalSize_) + "\r\n";
        }
        headers += "Content-Length: " + QByteArray::number(length) + "\r\n";
        headers += "Connection: close\r\n\r\n";
        if (!writeAll(client, headers.constData(), headers.size()) || head) return;

        QByteArray buffer(1024 * 1024, Qt::Uninitialized);
        qint64 offset = start;
        while (offset < end + 1 && !stop_.load()) {
            if (stallStarted_.load() && !stallFinished_.load()) waitOutStall();
            if (bytesSent_.load() >= stallAfterBytes_ && !stallStarted_.load()) waitOutStall();
            const qint64 toRead = std::min<qint64>(buffer.size(), end + 1 - offset);
            const ssize_t read = ::pread(fd_, buffer.data(), static_cast<size_t>(toRead), offset);
            if (read <= 0) break;
            if (!writeAll(client, buffer.constData(), read)) break;
            offset += read;
            bytesSent_.fetch_add(read);
        }
    }

    int fd_ = -1;
    int listenFd_ = -1;
    quint16 port_ = 0;
    qint64 totalSize_ = 0;
    qint64 stallAfterBytes_ = 0;
    std::chrono::milliseconds stallDuration_;
    std::atomic<bool> stop_{false};
    std::atomic<bool> stallStarted_{false};
    std::atomic<bool> stallFinished_{false};
    std::chrono::steady_clock::time_point stallDeadline_{};
    std::atomic<qint64> bytesSent_{0};
    std::thread acceptThread_;
    std::vector<std::thread> workers_;
    std::mutex clientsMutex_;
    QSet<int> clients_;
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
