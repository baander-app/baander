#include "books/book_view_module.h"
#include "platform/library_path.h"
#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"
#include "typography/fonts.h"

#include <QBuffer>
#include <QColor>
#include <QDataStream>
#include <QFile>
#include <QGuiApplication>
#include <QHash>
#include <QImage>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJSValue>
#include <QNetworkInterface>
#include <QPluginLoader>
#include <QQmlEngine>
#include <QQuickItem>
#include <QQuickWindow>
#include <QTemporaryDir>
#include <QTcpServer>
#include <QTest>
#include <QTimer>
#include <QUdpSocket>

#include <algorithm>
#include <functional>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander;

namespace {

/** A book in memory, whose files come in two parts and a moment later, as from a server. */
class BookInMemory final : public books::ViewHost
{
public:
    QHash<QString, QByteArray> files;
    /** Those of `files` that are pictures. Their head names another kind than they have, as that of a cover can. */
    QStringList pictures;
    /** It is on its way for ever. */
    QString late;
    QList<QJsonObject> events;
    QStringList asked;
    mutable int ruleReads = 0;
    int keysTaken = 0;

    QJsonObject last(const QString &type) const
    {
        for (qsizetype index = events.size(); index-- > 0;) {
            if (events[index][u"type"_s].toString() == type) return events[index];
        }
        return {};
    }

    void hear(const QString &event) override { events.append(QJsonDocument::fromJson(event.toUtf8()).object()); }
    std::function<void()> fetch(const QString &path, std::shared_ptr<books::FileReceiver> receiver) override
    {
        asked.append(path);
        if (path == late) return [receiver] {};
        if (!files.contains(path)) {
            receiver->fail();
            return [] {};
        }
        QTimer::singleShot(0, qApp, [receiver, bytes = files[path], isPicture = pictures.contains(path)] {
            receiver->begin(isPicture ? "image/jpeg" : "application/xhtml+xml",
                            {{"Content-Security-Policy", "default-src 'none'; img-src 'self'; style-src 'self' 'unsafe-inline'"}, {"X-Content-Type-Options", "nosniff"}});
            receiver->write(bytes.first(bytes.size() / 2));
            QTimer::singleShot(20, qApp, [receiver, rest = bytes.sliced(bytes.size() / 2)] {
                receiver->write(rest);
                receiver->finish();
            });
        });
        return [] {};
    }
    QByteArray fontRules() const override
    {
        ++ruleReads;
        return typography::bundledFontRules("fonts/");
    }
    void takeKeys() override { ++keysTaken; }
    void giveUp() override {}
};

/** Twenty seconds of silence. */
QByteArray silence()
{
    const int rate = 48000;
    const quint32 size = rate * 20 * 2;
    QByteArray file;
    QDataStream stream(&file, QIODevice::WriteOnly);
    stream.setByteOrder(QDataStream::LittleEndian);
    stream.writeRawData("RIFF", 4);
    stream << quint32(36 + size);
    stream.writeRawData("WAVEfmt ", 8);
    stream << quint32(16) << quint16(1) << quint16(1) << quint32(rate) << quint32(rate * 2) << quint16(2) << quint16(16);
    stream.writeRawData("data", 4);
    stream << size;
    return file + QByteArray(size, '\0');
}

QByteArray chapter(const QByteArray &body)
{
    return R"(<?xml version="1.0" encoding="utf-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Fyrmesteren</title></head><body>)" + body + "</body></html>";
}

/** A window with the view in it. */
class Reading
{
    QQuickWindow window_;
    QQmlEngine engine_;

public:
    const std::unique_ptr<QQuickItem> view;

    Reading(books::ViewModule *module, books::ViewHost *host) : view(module->createView(&engine_, host))
    {
        window_.resize(700, 800);
        if (!view) return;
        view->setParentItem(window_.contentItem());
        // The item with the content of a window has no size before the window is shown.
        view->setSize(window_.size());
        window_.show();
    }

    void send(const QJsonObject &command)
    {
        QMetaObject::invokeMethod(view.get(), "send", Q_ARG(QString, QString::fromUtf8(QJsonDocument(command).toJson(QJsonDocument::Compact))));
    }
    /** A book of one section with so many characters. A picture is one. */
    void open(int length = 36)
    {
        const QJsonObject command{
            {u"type"_s, u"open"_s}, {u"files"_s, QLatin1String(books::kFilesAddress) + u"fyr/"_s}, {u"title"_s, u"Fyrmesteren"_s},
            {u"language"_s, u"da"_s}, {u"rightToLeft"_s, false},
            {u"sections"_s, QJsonArray{QJsonObject{{u"number"_s, 1}, {u"length"_s, length}, {u"linear"_s, true}, {u"fixedSize"_s, QJsonValue::Null}, {u"side"_s, QJsonValue::Null}}}},
            {u"chapters"_s, QJsonArray()}, {u"marks"_s, QJsonArray()}, {u"at"_s, u"start"_s},
            {u"look"_s, QJsonObject{{u"flow"_s, u"pages"_s}, {u"pages"_s, u"one"_s}, {u"size"_s, 18}, {u"margins"_s, u"normal"_s},
                                    {u"lines"_s, u"printed"_s}, {u"paper"_s, u"printed"_s}, {u"simple"_s, false}}}};
        send(command);
    }
    QColor colorInTheMiddle()
    {
        const QImage shown = window_.grabWindow();
        return shown.pixelColor(shown.rect().center());
    }
    /** Has WebRTC of the page ask a server for its own address. */
    void askWithWebRtc(const QString &server)
    {
        const QString script = u"const peer = new RTCPeerConnection({ iceServers: [{ urls: '%1', username: 'x', credential: 'x' }] });"
                               "peer.createDataChannel('x'); peer.createOffer().then(offer => peer.setLocalDescription(offer));"_s.arg(server);
        QMetaObject::invokeMethod(view.get(), "runJavaScript", Q_ARG(QString, script), Q_ARG(QJSValue, QJSValue()));
    }
};

} // namespace

/** Loads the browser view for books beside the libmpv and the FFmpeg of the app, and reads a book in it. */
class BookViewModuleTest : public QObject
{
    Q_OBJECT

private slots:
    void readsABookBesideTheMediaLibraries()
    {
        // Our FFmpeg is in the process before the one that Qt WebEngine is linked with, and music plays all the while.
        QVERIFY(!playback::mpvDecoderCodecs().isEmpty());
        const QTemporaryDir directory;
        QFile song(directory.filePath(u"sang.wav"_s));
        QVERIFY(song.open(QIODevice::WriteOnly));
        song.write(silence());
        song.close();
        playback::MpvPlayer music;
        QString error;
        QVERIFY2(music.initialize({{u"ao"_s, u"null"_s}, {u"vo"_s, u"null"_s}, {u"config"_s, u"no"_s}}, &error), qPrintable(error));
        double position = 0;
        connect(&music, &playback::MediaBackend::positionChanged, this, [&position](double seconds) { position = seconds; });
        QVERIFY(music.load(song.fileName(), 0, false));
        QTRY_VERIFY(position > 0);
        QPluginLoader loader(QStringLiteral(BAANDER_BOOK_VIEW_MODULE));
        QCOMPARE(loader.metaData()[u"MetaData"_s].toObject()[QLatin1String(books::kVersion)].toString(), QStringLiteral(BAANDER_QT_VERSION));
        auto *module = qobject_cast<books::ViewModule *>(loader.instance());
        QVERIFY2(module != nullptr, qPrintable(loader.errorString()));

        BookInMemory book;
        book.files[u"fyr/1.xhtml"_s] = chapter("<h1>Første aften</h1><p>Fyret blinkede to gange.</p>"
                                               "<p><img src=\"https://baander.app/spion.png\" alt=\"\"/></p><script>document.body.textContent = 'overtaget'</script>");
        Reading reading(module, &book);
        QVERIFY(reading.view != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(!book.last(u"ready"_s).isEmpty(), 40000);
        QCOMPARE(book.ruleReads, 1);

        reading.open();
        // The script of the book would have taken these words away. The first places can be of a view that still gets its size.
        const auto text = [&book] { return book.last(u"place"_s)[u"pages"_s][0][u"text"_s].toString(); };
        QTRY_VERIFY2_WITH_TIMEOUT(text().contains(u"Fyret blinkede to gange."_s), qPrintable(text()), 40000);
        QCOMPARE(book.asked, QStringList{u"fyr/1.xhtml"_s});

        const double before = position;
        QTRY_VERIFY(position > before + 0.5);
    }

    void theSmallCoverStandsInForALargeOneThatIsOnItsWay()
    {
        QImage blue(30, 40, QImage::Format_RGB32);
        blue.fill(QColor(0, 0, 200));
        BookInMemory book;
        QBuffer bytes(&book.files[u"fyr/cover"_s]);
        QVERIFY(bytes.open(QIODevice::WriteOnly) && blue.save(&bytes, "PNG"));
        book.pictures = {u"fyr/cover"_s};
        book.files[u"fyr/1.xhtml"_s] = chapter("<p><img src=\"r/1.png\" alt=\"\"/></p>");
        book.late = u"fyr/r/1.png"_s;
        Reading reading(loadedModule(), &book);
        QVERIFY(reading.view != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(!book.last(u"ready"_s).isEmpty(), 40000);
        reading.open(1);
        reading.send({{u"type"_s, u"cover"_s}, {u"address"_s, QLatin1String(books::kFilesAddress) + u"fyr/cover"_s}});
        QTRY_COMPARE_WITH_TIMEOUT(reading.colorInTheMiddle(), QColor(0, 0, 200), 40000);
        // Either may come first.
        QTRY_VERIFY_WITH_TIMEOUT(book.asked.contains(book.late), 40000);
        QCOMPARE(reading.colorInTheMiddle(), QColor(0, 0, 200));
    }

    /** Neither makes a request that the view could refuse. */
    void neitherABookNorAScriptOpensAConnection()
    {
        QTcpServer named, turn;
        QVERIFY(named.listen(QHostAddress::LocalHost));
        QVERIFY(turn.listen(QHostAddress::LocalHost));
        BookInMemory book;
        book.files[u"fyr/1.xhtml"_s] = chapter("<p>Fyret blinkede to gange.</p><link rel=\"preconnect\" href=\"http://127.0.0.1:"
                                               + QByteArray::number(named.serverPort()) + "\"/>");
        Reading reading(loadedModule(), &book);
        QVERIFY(reading.view != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(!book.last(u"ready"_s).isEmpty(), 40000);
        reading.open();
        QTRY_VERIFY_WITH_TIMEOUT(!book.last(u"place"_s).isEmpty(), 40000);
        reading.askWithWebRtc(u"turn:127.0.0.1:%1?transport=tcp"_s.arg(turn.serverPort()));
        QTest::qWait(3000);
        QVERIFY(!named.hasPendingConnections());
        QVERIFY(!turn.hasPendingConnections());
    }

    void noScriptSendsPackets()
    {
        const QList<QHostAddress> addresses = QNetworkInterface::allAddresses();
        const auto own = std::ranges::find_if(addresses, [](const QHostAddress &address) {
            return address.protocol() == QHostAddress::IPv4Protocol && !address.isLoopback();
        });
        if (own == addresses.end()) QSKIP("WebRTC sends no UDP over the loopback interface alone.");
        QUdpSocket packets;
        QVERIFY(packets.bind(QHostAddress::AnyIPv4));
        BookInMemory book;
        Reading reading(loadedModule(), &book);
        QVERIFY(reading.view != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(!book.last(u"ready"_s).isEmpty(), 40000);
        reading.askWithWebRtc(u"stun:%1:%2"_s.arg(own->toString()).arg(packets.localPort()));
        QTest::qWait(3000);
        QVERIFY(!packets.hasPendingDatagrams());
    }

private:
    static books::ViewModule *loadedModule() { return qobject_cast<books::ViewModule *>(QPluginLoader(QStringLiteral(BAANDER_BOOK_VIEW_MODULE)).instance()); }
};

int main(int argc, char *argv[])
{
    // As after the launcher of the package, whose folder of media libraries the process of the browser view must not search.
    qputenv("BAANDER_QT_MEDIA_PATH", qgetenv("LD_LIBRARY_PATH"));
    platform::keepLibrariesToThisProcess();
    QGuiApplication application(argc, argv);
    typography::registerBundledFonts();
    BookViewModuleTest test;
    return QTest::qExec(&test, argc, argv);
}

#include "tst_book_view_module.moc"
