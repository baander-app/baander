#include "../app/desktop_fixture.h"

#include "app/now_playing.h"
#include "platform/media_controls.h"

#include <QBuffer>
#include <QDBusConnection>
#include <QDBusConnectionInterface>
#include <QDBusMessage>
#include <QDBusObjectPath>
#include <QDBusReply>
#include <QDBusVariant>
#include <QImage>

namespace {

const auto kService = u"org.mpris.MediaPlayer2.baander"_s;
const auto kPath = u"/org/mpris/MediaPlayer2"_s;
const auto kPlayer = u"org.mpris.MediaPlayer2.Player"_s;

/** A desktop shell's media panel: a program of its own on the private session bus that CTest starts. */
class Panel : public QObject
{
    Q_OBJECT

public:
    Panel()
    {
        bus_.connect(kService, kPath, u"org.freedesktop.DBus.Properties"_s, u"PropertiesChanged"_s, this,
                     SLOT(record(QString, QVariantMap, QStringList)));
        bus_.connect(kService, kPath, kPlayer, u"Seeked"_s, this, SLOT(recordSeek(qlonglong)));
    }

    ~Panel() override { QDBusConnection::disconnectFromBus(u"panel"_s); }

    bool isConnected() const { return bus_.isConnected(); }

    /** Waits in an event loop, because the player answers in this process too. */
    QVariant call(const QString &interface, const QString &method, const QVariantList &arguments = {})
    {
        QDBusMessage message = QDBusMessage::createMethodCall(kService, kPath, interface, method);
        message.setArguments(arguments);
        const QDBusMessage reply = bus_.call(message, QDBus::BlockWithGui);
        if (reply.type() == QDBusMessage::ErrorMessage) qWarning().noquote() << reply.errorMessage();
        return reply.arguments().value(0);
    }

    QVariant get(const QString &name, const QString &interface = kPlayer)
    {
        return call(u"org.freedesktop.DBus.Properties"_s, u"Get"_s, {interface, name}).value<QDBusVariant>().variant();
    }

    QVariantMap metadata() { return qdbus_cast<QVariantMap>(get(u"Metadata"_s)); }

    QVariantMap changes;
    QList<qlonglong> seeks;

private slots:
    void record(const QString &interface, const QVariantMap &changed, const QStringList &)
    {
        if (interface == kPlayer) changes.insert(changed);
    }

    void recordSeek(qlonglong position) { seeks.append(position); }

private:
    QDBusConnection bus_ = QDBusConnection::connectToBus(QDBusConnection::SessionBus, u"panel"_s);
};

} // namespace

class MprisControlsTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
        desktop_ = std::make_unique<Desktop>(*server_, directory_->path());
        player_ = std::make_unique<NowPlaying>(desktop_->controller.get());
        controls_ = baander::platform::createMediaControls(player_.get());
        QVERIFY(controls_ != nullptr);
        panel_ = std::make_unique<Panel>();
        QVERIFY2(panel_->isConnected(), "CTest runs this under dbus-run-session.");
    }

    void cleanup()
    {
        panel_.reset();
        controls_.reset();
        player_.reset();
        desktop_.reset();
        server_.reset();
    }

    void theApplicationIsNamedAndCanBeRaisedAndEnded()
    {
        const auto kApplication = u"org.mpris.MediaPlayer2"_s;
        QCOMPARE(panel_->get(u"Identity"_s, kApplication).toString(), u"Bånder"_s);
        QCOMPARE(panel_->get(u"DesktopEntry"_s, kApplication).toString(), u"app.baander"_s);
        QSignalSpy shows(controls_.get(), &baander::platform::MediaControls::showRequested);
        QSignalSpy quits(controls_.get(), &baander::platform::MediaControls::quitRequested);
        panel_->call(kApplication, u"Raise"_s);
        QCOMPARE(shows.size(), 1);
        panel_->call(kApplication, u"Quit"_s);
        QCOMPARE(quits.size(), 1);
    }

    void withoutAnythingToPlayNothingIsOffered()
    {
        QCOMPARE(panel_->get(u"PlaybackStatus"_s).toString(), u"Stopped"_s);
        QVERIFY(panel_->metadata().isEmpty());
        for (const QString &name : {u"CanPlay"_s, u"CanPause"_s, u"CanSeek"_s, u"CanGoNext"_s, u"CanGoPrevious"_s}) {
            QVERIFY2(!panel_->get(name).toBool(), qPrintable(name));
        }
    }

    void aPanelReadsWhatPlaysAndItsRequestsReachTheEngine()
    {
        MusicEngine &music = desktop_->music();
        QVERIFY(desktop_->playAlbum());
        music.seek(42);
        QTRY_COMPARE(panel_->changes.value(u"PlaybackStatus"_s).toString(), u"Playing"_s);
        const QVariantMap metadata = panel_->metadata();
        QCOMPARE(metadata.value(u"xesam:title"_s).toString(), u"One"_s);
        QCOMPARE(metadata.value(u"xesam:artist"_s).toStringList(), QStringList{u"ABBA"_s});
        QCOMPARE(metadata.value(u"xesam:album"_s).toString(), u"Gold"_s);
        QCOMPARE(metadata.value(u"mpris:length"_s).toLongLong(), 180'000'000);
        QCOMPARE(panel_->get(u"Position"_s).toLongLong(), 42'000'000);
        QTRY_COMPARE(panel_->seeks, QList<qlonglong>{42'000'000});
        const auto track = metadata.value(u"mpris:trackid"_s).value<QDBusObjectPath>();
        QVERIFY(!track.path().isEmpty());

        panel_->call(kPlayer, u"Seek"_s, {qlonglong(-12'000'000)});
        QCOMPARE(music.position(), 30.0);
        panel_->call(kPlayer, u"SetPosition"_s, {QVariant::fromValue(track), qlonglong(90'000'000)});
        QCOMPARE(music.position(), 90.0);
        panel_->call(kPlayer, u"SetPosition"_s, {QVariant::fromValue(track), qlonglong(181'000'000)});
        QCOMPARE(music.position(), 90.0);

        panel_->call(kPlayer, u"Pause"_s);
        QCOMPARE(music.state(), u"paused"_s);
        QTRY_COMPARE(panel_->changes.value(u"PlaybackStatus"_s).toString(), u"Paused"_s);
        panel_->call(kPlayer, u"PlayPause"_s);
        QCOMPARE(music.state(), u"playing"_s);

        panel_->call(kPlayer, u"Next"_s);
        QCOMPARE(music.currentIndex(), 1);
        QTRY_COMPARE(panel_->metadata().value(u"xesam:title"_s).toString(), u"Two"_s);
        // The panel dragged the slider of the track that has just ended.
        panel_->call(kPlayer, u"SetPosition"_s, {QVariant::fromValue(track), qlonglong(90'000'000)});
        QCOMPARE(music.position(), 0.0);

        panel_->call(u"org.freedesktop.DBus.Properties"_s, u"Set"_s,
                     {kPlayer, u"Volume"_s, QVariant::fromValue(QDBusVariant(0.25))});
        QCOMPARE(music.volume(), 0.25);
        QTRY_COMPARE(panel_->changes.value(u"Volume"_s).toDouble(), 0.25);
    }

    void aBookShowsItsChapterAndItsRate()
    {
        server_->others = bookHandler;
        QCOMPARE(panel_->get(u"MaximumRate"_s).toDouble(), 1.0);
        QVERIFY(desktop_->playBook());
        QTRY_COMPARE(panel_->changes.value(u"Rate"_s).toDouble(), 1.25);
        QCOMPARE(panel_->get(u"MinimumRate"_s).toDouble(), 0.5);
        QCOMPARE(panel_->get(u"MaximumRate"_s).toDouble(), 3.0);
        const QVariantMap metadata = panel_->metadata();
        QCOMPARE(metadata.value(u"xesam:title"_s).toString(), u"Chapter 2"_s);
        QCOMPARE(metadata.value(u"xesam:album"_s).toString(), u"The Lighthouse Keeper"_s);
        QCOMPARE(metadata.value(u"xesam:artist"_s).toStringList(), QStringList{u"Ellen Winther"_s});
        QCOMPARE(metadata.value(u"mpris:length"_s).toLongLong(), 1'200'000'000);
        QCOMPARE(panel_->get(u"Position"_s).toLongLong(), 300'000'000);

        const auto &spoken = desktop_->controller->spokenPlayer();
        panel_->call(kPlayer, u"Seek"_s, {qlonglong(30'000'000)});
        QCOMPARE(spoken.position(), 1530.0);
        const auto track = metadata.value(u"mpris:trackid"_s).value<QDBusObjectPath>();
        panel_->call(kPlayer, u"SetPosition"_s, {QVariant::fromValue(track), qlonglong(60'000'000)});
        QCOMPARE(spoken.position(), 1260.0);
        // A skip goes past the beginning of the chapter.
        panel_->call(kPlayer, u"Seek"_s, {qlonglong(-90'000'000)});
        QCOMPARE(spoken.position(), 1170.0);
        QTRY_COMPARE(panel_->metadata().value(u"xesam:title"_s).toString(), u"The Storm"_s);
        panel_->call(kPlayer, u"Next"_s);
        QCOMPARE(spoken.position(), 1200.0);

        const auto setRate = [this](double rate) {
            panel_->call(u"org.freedesktop.DBus.Properties"_s, u"Set"_s, {kPlayer, u"Rate"_s, QVariant::fromValue(QDBusVariant(rate))});
        };
        setRate(1.5);
        QCOMPARE(spoken.rate(), 1.5);
        setRate(4);
        QCOMPARE(spoken.rate(), 1.5);
        setRate(0);
        QCOMPARE(spoken.state(), baander::client::MusicState::Paused);
    }

    void radioOffersNoSeek()
    {
        QVERIFY(desktop_->playAlbum());
        QTRY_VERIFY(panel_->changes.value(u"CanSeek"_s).toBool());
        QVERIFY(desktop_->music().playRadioStream(u"https://radio.baander.app/stream"_s, u"Nova"_s, u"station-1"_s));
        QTRY_VERIFY(!panel_->changes.value(u"CanSeek"_s).toBool());
        QVERIFY(!panel_->get(u"CanSeek"_s).toBool());
        QVERIFY(!panel_->get(u"CanGoNext"_s).toBool());
        QVERIFY(!panel_->metadata().contains(u"mpris:length"_s));
    }

    void artworkIsAFileThePanelCanRead()
    {
        QImage cover(8, 8, QImage::Format_RGB32);
        cover.fill(Qt::red);
        QByteArray bytes;
        QBuffer buffer(&bytes);
        QVERIFY(cover.save(&buffer, "PNG"));
        server_->others = [bytes](const LocalHttpServer::Request &request) {
            if (request.path != "/api/albums/album-1/cover") return mediaFixtureHandler(request);
            return LocalHttpServer::Response{200, {{"Content-Type", "image/png"}}, bytes};
        };
        QVERIFY(desktop_->playAlbum());
        QTRY_VERIFY(panel_->metadata().contains(u"mpris:artUrl"_s));
        const QUrl url(panel_->metadata().value(u"mpris:artUrl"_s).toString());
        QCOMPARE(QImage(url.toLocalFile()).pixelColor(1, 1), QColor(Qt::red));
    }

    void theNameIsGivenUpAtTheEnd()
    {
        const auto registered = [] { return QDBusConnection::sessionBus().interface()->isServiceRegistered(kService).value(); };
        QVERIFY(registered());
        controls_.reset();
        QVERIFY(!registered());
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
    std::unique_ptr<Desktop> desktop_;
    std::unique_ptr<NowPlaying> player_;
    std::unique_ptr<baander::platform::MediaControls> controls_;
    std::unique_ptr<Panel> panel_;
};

QTEST_GUILESS_MAIN(MprisControlsTest)
#include "tst_mpris_controls.moc"
