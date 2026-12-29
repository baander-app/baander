#include "playback/mpv_video_player.h"

#include <QCoreApplication>
#include <QFile>
#include <QSignalSpy>
#include <QStringList>
#include <QTest>
#include <QVariantMap>

#include <memory>
#include <utility>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::playback;

namespace {

/** Reports what a test tells it to. A file loads inside load(), as a local one does in mpv. */
class FakeBackend final : public MediaBackend
{
public:
    bool isAvailable() const override { return true; }
    bool initialize(const QMap<QString, QString> &, QString *) override { return true; }
    bool load(const QString &url, double, bool, const QString &) override
    {
        urls.append(url);
        ++entry;
        if (loads) emit fileLoaded(entry);
        return true;
    }
    void stop() override {}
    void setPaused(bool paused) override { emit pauseChanged(paused); }
    void seek(double seconds) override
    {
        seeks.append(seconds);
        if (settles) emit playbackRestarted();
    }
    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    bool addSubtitleFile(const QString &path, const QString &, const QString &) override
    {
        subtitles.append(path);
        return true;
    }
    bool removeExternalSubtitles() override { return true; }
    double position() const override { return at; }
    double duration() const override { return length; }
    bool isPaused() const override { return false; }
    QVariantList tracks() const override { return {}; }
    QString propertyString(const QString &) const override { return {}; }
    double propertyDouble(const QString &, double fallback) const override { return fallback; }
    qint64 lastEntryId() const override { return entry; }
    bool setPropertyString(const QString &name, const QString &value) override
    {
        properties.insert(name, value);
        writes.append(name + u'=' + value);
        return true;
    }
    QVariant property(const QString &name) const override { return name == u"chapter-list"_s ? QVariant(chapters) : QVariant(); }

    qint64 entry = 0;
    double length = 0;
    double at = 0;
    /** A file loads and a seek arrives at once. */
    bool loads = true;
    bool settles = true;
    QList<double> seeks;
    QStringList writes;
    QStringList urls;
    QStringList subtitles;
    QVariantList chapters;
    QMap<QString, QString> properties;
};

QVariantMap track(const QString &type, int index, const QString &language, bool selected, const QVariantMap &raw = {})
{
    return {{u"type"_s, type}, {u"ffIndex"_s, index}, {u"language"_s, language}, {u"codec"_s, u"aac"_s},
            {u"demuxChannelCount"_s, 2}, {u"selected"_s, selected}, {u"raw"_s, raw}};
}

struct Fixture
{
    Fixture()
    {
        auto fake = std::make_unique<FakeBackend>();
        backend = fake.get();
        player.setBackend(std::move(fake));
        client::PlayerHandlers handlers;
        const auto note = [this](const char *what) { return [this, what](client::ItemId id) { events.append(QString::fromLatin1(what) + QString::number(id)); }; };
        handlers.started = note("started ");
        handlers.settled = note("settled ");
        handlers.ended = [this](client::ItemId id, client::PlayerEnd reason) {
            events.append((reason == client::PlayerEnd::Finished ? u"finished "_s : u"failed "_s) + QString::number(id));
        };
        handlers.pauseChanged = [this](client::ItemId id, bool paused) { events.append((paused ? u"paused "_s : u"resumed "_s) + QString::number(id)); };
        handlers.contentsChanged = [this](client::ItemId, const client::ItemContents &found) { contents = found; };
        handlers.hdrChanged = [this](client::ItemId, bool to) { hdr = to; };
        handlers.passthroughChanged = [this](client::ItemId, bool to) { passthrough = to; };
        player.setHandlers(std::move(handlers));
    }

    void open(client::ItemId id, const char *url = "https://media.baander.app/film")
    {
        client::PlayerItem item;
        item.id = id;
        item.url = url;
        item.staysAtEnd = true;
        QVERIFY(player.open(item, false).has_value());
        QCoreApplication::processEvents();
    }

    FakeBackend *backend = nullptr;
    QMap<QString, QString> options;
    MpvVideoPlayer player{[this] { return options; }};
    QStringList events;
    std::optional<client::ItemContents> contents;
    std::optional<bool> hdr;
    std::optional<bool> passthrough;
};

} // namespace

class MpvVideoPlayerTest : public QObject
{
    Q_OBJECT

private slots:
    void whatACommandCausesIsReportedAfterIt()
    {
        Fixture fixture;
        client::PlayerItem item;
        item.id = 1;
        item.url = "https://media.baander.app/film";
        QVERIFY(fixture.player.open(item, false).has_value());
        fixture.player.seek(1, 30);
        QCOMPARE(fixture.events, QStringList());
        QTRY_COMPARE(fixture.events, (QStringList{u"started 1"_s, u"settled 1"_s}));
        // The pause that the core asked for is no news, the one of a remote control is.
        fixture.player.setPaused(1, true);
        emit fixture.backend->pauseChanged(true);
        emit fixture.backend->pauseChanged(false);
        QCOMPARE(fixture.events.mid(2), (QStringList{u"resumed 1"_s}));
    }

    void anItemThatWasReplacedReportsNothing()
    {
        Fixture fixture;
        fixture.open(1);
        const qint64 before = fixture.backend->entry;
        fixture.open(2);
        fixture.events.clear();
        emit fixture.backend->endFile(u"error"_s, before);
        emit fixture.backend->endFile(u"stop"_s, fixture.backend->entry);
        QCOMPARE(fixture.events, QStringList());
        fixture.player.seek(1, 30);
        QCoreApplication::processEvents();
        QCOMPARE(fixture.events, QStringList());
        emit fixture.backend->propertyChanged(u"eof-reached"_s, true);
        QCOMPARE(fixture.events, QStringList{u"finished 2"_s});
        fixture.player.close(2);
        emit fixture.backend->endFile(u"error"_s, fixture.backend->entry);
        QCOMPARE(fixture.events.size(), 1);
    }

    void aChangeOfOutputGoesOnInTheOpenFile()
    {
        Fixture fixture;
        fixture.options = {{u"vo"_s, u"gpu-next"_s}, {u"hwdec"_s, u"auto"_s}, {u"title"_s, u"Bånder"_s}};
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->writes, QStringList());
        fixture.open(1);
        emit fixture.backend->playbackRestarted();
        fixture.backend->at = 42.5;
        fixture.backend->writes.clear();
        fixture.options.insert(u"vo"_s, u"null"_s);
        fixture.options.insert(u"hwdec"_s, u"auto-safe"_s);
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->writes, (QStringList{u"vo=null"_s, u"hwdec=auto-safe"_s}));
        QCOMPARE(fixture.backend->seeks, QList<double>{42.5});

        // The place that a skip goes to counts, not the one it has not left yet.
        fixture.backend->settles = false;
        fixture.player.seek(1, 60);
        fixture.backend->writes.clear();
        fixture.options.insert(u"vo"_s, u"libmpv"_s);
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->writes, (QStringList{u"hwdec=auto-safe"_s, u"vo=libmpv"_s}));
        QCOMPARE(fixture.backend->seeks, (QList<double>{42.5, 60, 60}));
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->seeks.size(), 3);
        QCOMPARE(fixture.backend->urls.size(), 1);
        emit fixture.backend->playbackRestarted();

        // A file that is still being opened starts where it was asked to.
        client::PlayerItem next;
        next.id = 2;
        next.url = "https://media.baander.app/next";
        next.start = 7;
        fixture.backend->loads = false;
        QVERIFY(fixture.player.open(next, true).has_value());
        fixture.options.insert(u"vo"_s, u"null"_s);
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->seeks.size(), 3);
        emit fixture.backend->fileLoaded(fixture.backend->entry);
        fixture.options.insert(u"vo"_s, u"libmpv"_s);
        fixture.player.changeOutput();
        QCOMPARE(fixture.backend->seeks.last(), 7.0);
    }

    void theContentsOfAFileAreItsOwnTracksAndItsChapters()
    {
        Fixture fixture;
        fixture.backend->chapters = {QVariantMap{{u"time"_s, 0.0}, {u"title"_s, u"Opening"_s}}, QVariantMap{{u"time"_s, 60.0}, {u"title"_s, u"Heist"_s}}};
        fixture.open(1);
        QVERIFY(!fixture.contents);
        QVariantMap external = track(u"sub"_s, 0, u"eng"_s, true);
        external.insert(u"external"_s, true);
        QVariantMap pictures = track(u"sub"_s, 4, u"dan"_s, false);
        pictures.insert(u"codec"_s, u"hdmv_pgs_subtitle"_s);
        emit fixture.backend->tracksChanged({track(u"video"_s, 0, {}, true), track(u"audio"_s, 1, u"eng"_s, false, {{u"default"_s, true}}),
                                             track(u"audio"_s, 2, u"dan"_s, true, {{u"commentary"_s, true}}), pictures, external});
        QVERIFY(fixture.contents);
        const client::ItemContents &found = *fixture.contents;
        QCOMPARE(found.audioTracks.size(), 2);
        QCOMPARE(found.audioTracks[0], (client::AudioTrack{.key = "1", .index = 1, .language = "eng", .title = {}, .codec = "aac", .channels = 2, .isDefault = true}));
        QVERIFY(found.audioTracks[1].isCommentary);
        QCOMPARE(found.playingAudio, 2);
        QCOMPARE(found.subtitleTracks.size(), 1);
        QVERIFY(!found.subtitleTracks[0].isText);

        // The length of the file arrives last, and the last chapter goes up to it.
        fixture.backend->length = 90;
        emit fixture.backend->durationChanged(90);
        QCOMPARE(found.chapters.size(), 2);
        QCOMPARE(found.chapters[0].end, 60.0);
        QCOMPARE(found.chapters[1].end, 90.0);
    }

    void aSubtitleFileLastsAsLongAsItIsShown()
    {
        Fixture fixture;
        fixture.open(1);
        const client::SubtitleFile file{.bytes = "WEBVTT\n", .format = "vtt", .title = "Dansk", .language = "da", .fonts = {}};
        QVERIFY(fixture.player.showSubtitleFile(1, file));
        QVERIFY(fixture.player.showSubtitleFile(1, file));
        QVERIFY(!QFile::exists(fixture.backend->subtitles.at(0)));
        QVERIFY(QFile::exists(fixture.backend->subtitles.at(1)));
        fixture.player.close(1);
        QVERIFY(!QFile::exists(fixture.backend->subtitles.at(1)));
        QVERIFY(!fixture.player.showSubtitleFile(1, file));
    }

    void thePictureAndTheSoundSayHowTheyArePlayed()
    {
        Fixture fixture;
        fixture.open(1);
        // A screen in HDR gets a film in SDR as PQ too.
        emit fixture.backend->propertyChanged(u"video-target-params"_s, QVariantMap{{u"gamma"_s, u"pq"_s}});
        QCOMPARE(fixture.hdr, false);
        emit fixture.backend->propertyChanged(u"video-params"_s, QVariantMap{{u"gamma"_s, u"hlg"_s}});
        QCOMPARE(fixture.hdr, true);
        emit fixture.backend->propertyChanged(u"video-target-params"_s, QVariantMap{{u"gamma"_s, u"bt.1886"_s}});
        QCOMPARE(fixture.hdr, false);
        emit fixture.backend->propertyChanged(u"audio-out-params"_s, QVariantMap{{u"format"_s, u"spdif-ac3"_s}});
        QCOMPARE(fixture.passthrough, true);
        emit fixture.backend->propertyChanged(u"audio-out-params"_s, QVariantMap{{u"format"_s, u"float"_s}});
        QCOMPARE(fixture.passthrough, false);
    }
};

QTEST_GUILESS_MAIN(MpvVideoPlayerTest)
#include "tst_mpv_video_player.moc"
