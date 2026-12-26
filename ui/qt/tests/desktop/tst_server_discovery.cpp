#include "desktop/desktop_settings.h"
#include "desktop/server_discovery.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QNetworkDatagram>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUdpSocket>

using namespace Qt::StringLiterals;
using namespace baander::desktop;

namespace {

/** A server on 127.0.0.1 that sends the configured answers to every discovery request. */
class Responder : public QObject
{
public:
    Responder()
    {
        socket_.bind(QHostAddress::LocalHost, 0);
        connect(&socket_, &QUdpSocket::readyRead, this, [this] {
            while (socket_.hasPendingDatagrams()) {
                const QNetworkDatagram request = socket_.receiveDatagram();
                requests.append(request.data());
                for (const QByteArray &answer : std::as_const(answers)) {
                    socket_.writeDatagram(request.makeReply(answer));
                }
            }
        });
    }

    ServerDiscoveryOptions options(int intervalMs = 20, int expiryMs = 60000) const
    {
        ServerDiscoveryOptions options;
        options.port = socket_.localPort();
        options.broadcastIntervalMs = intervalMs;
        options.expiryMs = expiryMs;
        options.targets = QList<QHostAddress>{QHostAddress(QHostAddress::LocalHost)};
        return options;
    }

    QList<QByteArray> answers;
    QList<QByteArray> requests;

private:
    QUdpSocket socket_;
};

QJsonObject announcement(const QString &url = u"https://baander.app"_s, const QString &name = u"Home"_s)
{
    return {{u"name"_s, name}, {u"url"_s, url}, {u"version"_s, u"1.2.0"_s},
            {u"api_version"_s, u"1"_s}, {u"timestamp"_s, u"now"_s}};
}

QByteArray json(const QJsonObject &object)
{
    return QJsonDocument(object).toJson(QJsonDocument::Compact);
}

QStringList urls(const ServerDiscovery &discovery)
{
    QStringList result;
    for (const QVariant &server : discovery.servers()) {
        result.append(server.toMap().value(u"url"_s).toString());
    }
    return result;
}

} // namespace

class ServerDiscoveryTest : public QObject
{
    Q_OBJECT

private slots:
    void listsAnAnswerOnceHoweverOftenItIsRepeated()
    {
        Responder responder;
        responder.answers = {json(announcement())};
        ServerDiscovery discovery(responder.options());
        QSignalSpy changed(&discovery, &ServerDiscovery::serversChanged);
        QVERIFY(!discovery.searching());

        discovery.start();
        QVERIFY(discovery.searching());
        QTRY_VERIFY(responder.requests.size() >= 4);

        QCOMPARE(responder.requests.first(), QByteArray("BAANDER_DISCOVER"));
        QCOMPARE(discovery.servers().size(), 1);
        QCOMPARE(changed.size(), 1);
        const QVariantMap server = discovery.servers().first().toMap();
        QCOMPARE(server.value(u"name"_s).toString(), u"Home"_s);
        QCOMPARE(server.value(u"url"_s).toString(), u"https://baander.app"_s);
        QCOMPARE(server.value(u"version"_s).toString(), u"1.2.0"_s);
        QCOMPARE(server.value(u"address"_s).toString(), u"127.0.0.1"_s);
        QCOMPARE(server.value(u"encrypted"_s).toBool(), true);
    }

    void offersTheOriginOfTheAnnouncedAddress_data()
    {
        QTest::addColumn<QString>("announced");
        QTest::addColumn<QString>("origin");
        QTest::addColumn<bool>("encrypted");
        const auto row = [](const char *announced, const char *origin, bool encrypted) {
            QTest::newRow(announced) << QString::fromLatin1(announced) << QString::fromLatin1(origin) << encrypted;
        };
        row("http://192.168.1.10:8080/music", "http://192.168.1.10:8080", false);
        row("http://10.0.0.7/", "http://10.0.0.7", false);
        row("http://172.31.255.1:8080", "http://172.31.255.1:8080", false);
        row("http://127.0.0.1:8080/music", "http://127.0.0.1:8080", false);
        row("http://[::1]:8080/music", "http://[::1]:8080", false);
        row("http://[fd12:3456::7]:8080/", "http://[fd12:3456::7]:8080", false);
        row("http://nas.local:8080", "http://nas.local:8080", false);
        row("HTTP://Media.Local:80/music", "http://media.local", false);
        row("https://server.baander.app:8443/music?label=\"<server>\"", "https://server.baander.app:8443", true);
        row("https://user:secret@server.baander.app:443/#top", "https://server.baander.app", true);
        row("https://203.0.113.5/", "https://203.0.113.5", true);
    }

    void offersTheOriginOfTheAnnouncedAddress()
    {
        QFETCH(QString, announced);
        QFETCH(QString, origin);
        QFETCH(bool, encrypted);
        Responder responder;
        responder.answers = {json(announcement(announced))};
        ServerDiscovery discovery(responder.options());
        discovery.start();
        QTRY_COMPARE(urls(discovery), QStringList{origin});
        QCOMPARE(discovery.servers().first().toMap().value(u"encrypted"_s).toBool(), encrypted);
    }

    void ignoresMalformedOversizedAndRefusedAnswers()
    {
        Responder responder;
        responder.answers = {"{", "null", "[]", "\"server\""};
        const QStringList fields = announcement().keys();
        for (const QString &field : fields) {
            QJsonObject missing = announcement(u"https://missing.baander.app"_s);
            missing.remove(field);
            responder.answers.append(json(missing));
            QJsonObject number = announcement(u"https://number.baander.app"_s);
            number.insert(field, 42);
            responder.answers.append(json(number));
            QJsonObject oversized = announcement(u"https://long.baander.app"_s);
            oversized.insert(field, oversized.value(field).toString() + QString(256, u'x'));
            responder.answers.append(json(oversized));
        }
        for (const char *url : {"/music", "//server.baander.app/music", "ftp://server.baander.app/music", "http://",
                                "http://203.0.113.5/", "http://media.baander.app/", "http://100.64.0.1/",
                                "http://169.254.10.1/", "http://[2001:db8::1]/", "http://local/"}) {
            responder.answers.append(json(announcement(QString::fromLatin1(url))));
        }
        // Sent last, so its arrival shows that every answer before it has been read.
        responder.answers.append(json(announcement(u"https://last.baander.app"_s, QString(256, u'n'))));

        ServerDiscovery discovery(responder.options());
        discovery.start();
        QTRY_VERIFY(urls(discovery).contains(u"https://last.baander.app"_s));
        QCOMPARE(urls(discovery), QStringList{u"https://last.baander.app"_s});
    }

    void showsTheLatestAnswerOfAKnownServer()
    {
        Responder responder;
        responder.answers = {json(announcement())};
        ServerDiscovery discovery(responder.options());
        discovery.start();
        QTRY_COMPARE(discovery.servers().size(), 1);
        responder.answers = {json(announcement(u"https://baander.app"_s, u"Renamed"_s))};
        QTRY_COMPARE(discovery.servers().first().toMap().value(u"name"_s).toString(), u"Renamed"_s);
        QCOMPARE(discovery.servers().size(), 1);
    }

    void keepsAtMostSixtyFourServers()
    {
        Responder responder;
        for (int index = 0; index < 65; ++index) {
            responder.answers.append(json(announcement(u"https://server-%1.baander.app"_s.arg(index))));
        }
        ServerDiscovery discovery(responder.options(60000));
        discovery.start();
        QTRY_VERIFY(urls(discovery).contains(u"https://server-64.baander.app"_s));
        QCOMPARE(discovery.servers().size(), 64);
        QVERIFY(!urls(discovery).contains(u"https://server-0.baander.app"_s));
    }

    void dropsAServerThatStopsAnswering()
    {
        Responder responder;
        responder.answers = {json(announcement())};
        ServerDiscovery discovery(responder.options(20, 200));
        discovery.start();
        QTRY_COMPARE(discovery.servers().size(), 1);
        responder.answers.clear();
        QTRY_COMPARE(discovery.servers().size(), 0);
        QVERIFY(discovery.searching());
    }

    void stopEndsTheRequestsAndForgetsTheServers()
    {
        Responder responder;
        responder.answers = {json(announcement())};
        ServerDiscovery discovery(responder.options());
        discovery.start();
        QTRY_COMPARE(discovery.servers().size(), 1);

        discovery.stop();
        QVERIFY(!discovery.searching());
        QVERIFY(discovery.servers().isEmpty());
        QTest::qWait(50); // drains requests sent before the stop
        const qsizetype sent = responder.requests.size();
        QTest::qWait(150);
        QCOMPARE(responder.requests.size(), sent);

        discovery.start();
        QTRY_COMPARE(discovery.servers().size(), 1);
    }

    void hardwareDecodingIsOnUntilSwitchedOffAndStaysOff()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        {
            DesktopSettings settings(file);
            QVERIFY(settings.hardwareDecoding());
            QSignalSpy changed(&settings, &DesktopSettings::hardwareDecodingChanged);
            QVERIFY(settings.setHardwareDecoding(false));
            QVERIFY(!settings.hardwareDecoding());
            QCOMPARE(changed.size(), 1);
        }
        DesktopSettings restarted(file);
        QVERIFY(!restarted.hardwareDecoding());
    }

    void refreshRateMatchingIsOnUntilSwitchedOffAndStaysOff()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        {
            DesktopSettings settings(file);
            QVERIFY(settings.refreshRateMatching());
            QSignalSpy changed(&settings, &DesktopSettings::refreshRateMatchingChanged);
            QVERIFY(settings.setRefreshRateMatching(false));
            QVERIFY(settings.setRefreshRateMatching(false));
            QCOMPARE(changed.size(), 1);
        }
        QVERIFY(!DesktopSettings(file).refreshRateMatching());
    }

    void whatTheWindowDoesOutOfViewIsOnUntilSwitchedOffAndStaysOff()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        {
            DesktopSettings settings(file);
            QVERIFY(settings.keepPlayingWhenClosed());
            QVERIFY(settings.desktopNotifications());
            QVERIFY(!settings.closingExplained());
            QSignalSpy closing(&settings, &DesktopSettings::keepPlayingWhenClosedChanged);
            QSignalSpy notifications(&settings, &DesktopSettings::desktopNotificationsChanged);
            QVERIFY(settings.setKeepPlayingWhenClosed(false));
            QVERIFY(settings.setDesktopNotifications(false));
            QVERIFY(settings.setClosingExplained());
            QCOMPARE(closing.size(), 1);
            QCOMPARE(notifications.size(), 1);
        }
        DesktopSettings restarted(file);
        QVERIFY(!restarted.keepPlayingWhenClosed());
        QVERIFY(!restarted.desktopNotifications());
        QVERIFY(restarted.closingExplained());
    }

    void keepsTheWidthOfTheContextPanel()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        {
            DesktopSettings settings(file);
            QCOMPARE(settings.contextPanelWidth(), 0);
            QSignalSpy changed(&settings, &DesktopSettings::contextPanelWidthChanged);
            QVERIFY(settings.setContextPanelWidth(480));
            QVERIFY(settings.setContextPanelWidth(480));
            QCOMPARE(changed.size(), 1);
        }
        QCOMPARE(DesktopSettings(file).contextPanelWidth(), 480);
    }

    void keepsTheTextSizeWithinItsRange()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        {
            DesktopSettings settings(file);
            QCOMPARE(settings.textSize(), 100);
            QSignalSpy changed(&settings, &DesktopSettings::textSizeChanged);
            QVERIFY(settings.setTextSize(115));
            QVERIFY(settings.setTextSize(115));
            QCOMPARE(changed.size(), 1);
        }
        QCOMPARE(DesktopSettings(file).textSize(), 115);
        QSettings(file, QSettings::IniFormat).setValue(u"textSize"_s, 900);
        QCOMPARE(DesktopSettings(file).textSize(), 130);
        QSettings(file, QSettings::IniFormat).setValue(u"textSize"_s, 50);
        QCOMPARE(DesktopSettings(file).textSize(), 100);
    }

    void keepsTheViewsOfEachAccount()
    {
        QTemporaryDir directory;
        const QString file = directory.filePath(u"desktop.ini"_s);
        const QString columns = u"{\"order\":[\"#\",\"year\",\"title\"],\"widths\":{\"title\":420}}"_s;
        {
            DesktopSettings settings(file);
            QCOMPARE(settings.viewState(u"member-1"_s, u"songList"_s), QString());
            QVERIFY(settings.setViewState(u"member-1"_s, u"songList"_s, columns));
        }
        DesktopSettings restarted(file);
        QCOMPARE(restarted.viewState(u"member-1"_s, u"songList"_s), columns);
        QCOMPARE(restarted.viewState(u"member-2"_s, u"songList"_s), QString());
    }

    void keepsTheValueWhenItCannotBeSaved()
    {
        QTemporaryDir directory;
        // A directory in place of the settings file cannot be written.
        DesktopSettings settings(directory.path());
        QVERIFY(!settings.setHardwareDecoding(false));
        QVERIFY(settings.hardwareDecoding());
        QVERIFY(!settings.setKeepPlayingWhenClosed(false));
        QVERIFY(settings.keepPlayingWhenClosed());
        QVERIFY(!settings.setDesktopNotifications(false));
        QVERIFY(settings.desktopNotifications());
        QVERIFY(!settings.setViewState(u"member-1"_s, u"songList"_s, u"{}"_s));
    }
};

QTEST_GUILESS_MAIN(ServerDiscoveryTest)
#include "tst_server_discovery.moc"
