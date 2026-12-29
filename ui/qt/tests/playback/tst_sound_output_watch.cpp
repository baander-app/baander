#include "playback/sound_output_watch.h"

#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace std::chrono_literals;
using baander::playback::MediaBackend;
using baander::playback::SoundOutputWatch;

namespace {

class FakeBackend final : public MediaBackend
{
public:
    bool isAvailable() const override { return true; }
    bool initialize(const QMap<QString, QString> &, QString *) override { return true; }
    bool load(const QString &, double, bool, const QString &) override { return true; }
    void stop() override {}
    void setPaused(bool to) override
    {
        paused = to;
        emit pauseChanged(to);
    }
    void seek(double) override {}
    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    double position() const override { return 0; }
    double duration() const override { return 0; }
    bool isPaused() const override { return paused; }
    QVariantList tracks() const override { return {}; }
    QString propertyString(const QString &) const override { return {}; }
    double propertyDouble(const QString &, double fallback) const override { return fallback; }
    bool observeProperty(const QString &name) override
    {
        observed.append(name);
        return true;
    }
    bool command(const QStringList &arguments, QString *) override
    {
        reloads += arguments == QStringList{u"ao-reload"_s};
        return true;
    }

    bool paused = false;
    int reloads = 0;
    QStringList observed;
};

QVariantList devices(const QStringList &names)
{
    QVariantList list;
    for (const QString &name : names) list.append(QVariantMap{{u"name"_s, name}, {u"description"_s, name}});
    return list;
}

const QStringList kOnlyAlsa{u"auto"_s, u"alsa"_s, u"alsa/upmix"_s};
const QStringList kWithPipeWire = kOnlyAlsa + QStringList{u"pipewire"_s, u"pipewire/headset"_s};

struct Fixture
{
    explicit Fixture(std::chrono::milliseconds pause = 1h)
        : watch(pause)
    {
        watch.follow(&backend, {});
        report(kWithPipeWire);
        watch.start();
    }

    void report(const QStringList &names) { watch.propertyChanged(u"audio-device-list"_s, devices(names)); }
    void plays(const QString &output) { watch.propertyChanged(u"current-ao"_s, output.isEmpty() ? QVariant() : QVariant(output)); }

    FakeBackend backend;
    SoundOutputWatch watch;
    QSignalSpy changes{&watch, &SoundOutputWatch::lostChanged};
};

} // namespace

class SoundOutputWatchTest : public QObject
{
    Q_OBJECT

private slots:
    void aLostOutputIsAskedForUntilOneOpens()
    {
        Fixture f(20ms);
        f.plays(u"pipewire"_s);
        QVERIFY(!f.watch.isLost());
        f.plays({});
        QVERIFY(!f.watch.isLost());
        f.plays(u"null"_s);
        QVERIFY(f.watch.isLost());
        QTRY_VERIFY(f.backend.reloads >= 1);
        // mpv has no output for a moment while it tries, and nobody needs to hear of that.
        f.plays({});
        f.plays(u"null"_s);
        QTRY_VERIFY(f.backend.reloads >= 3);
        f.plays(u"pipewire"_s);
        QVERIFY(!f.watch.isLost());
        QCOMPARE(f.changes.size(), 2);
        const int reloads = f.backend.reloads;
        QTest::qWait(100);
        QCOMPARE(f.backend.reloads, reloads);
    }

    void aFilmWhoseOutputHasGoneIsFreedAtOnce()
    {
        Fixture f;
        f.plays(u"pipewire"_s);
        f.report(kOnlyAlsa);
        QCOMPARE(f.backend.reloads, 1);
        f.report(kOnlyAlsa);
        QCOMPARE(f.backend.reloads, 1);
    }

    void alsoWhileItIsPaused()
    {
        Fixture f;
        f.plays(u"pipewire"_s);
        f.backend.setPaused(true);
        f.report(kOnlyAlsa);
        QCOMPARE(f.backend.reloads, 1);
    }

    void aListThatStaysBehindAsksForNothing()
    {
        Fixture f;
        f.plays(u"null"_s);
        f.report(kOnlyAlsa);
        // The sound service is there again, and mpv's list does not know it yet.
        f.plays(u"pipewire"_s);
        f.plays({});
        f.plays(u"pipewire"_s);
        QCOMPARE(f.backend.reloads, 0);
        QVERIFY(!f.watch.isLost());
    }

    void anotherDeviceOfTheSameOutputIsNoReason()
    {
        Fixture f;
        f.plays(u"pipewire"_s);
        f.report(kOnlyAlsa + QStringList{u"pipewire"_s, u"pipewire/speakers"_s});
        QCOMPARE(f.backend.reloads, 0);
    }

    void aNewDeviceAndTheEndOfAPauseTryAtOnce_data()
    {
        QTest::addColumn<bool>("paused");
        QTest::newRow("playing") << false;
        QTest::newRow("paused") << true;
    }

    void aNewDeviceAndTheEndOfAPauseTryAtOnce()
    {
        QFETCH(bool, paused);
        Fixture f;
        f.report(kOnlyAlsa);
        f.plays(u"null"_s);
        f.backend.setPaused(paused);
        const int before = f.backend.reloads;
        f.report(kWithPipeWire);
        QCOMPARE(f.backend.reloads, before + 1);
        f.backend.setPaused(false);
        QCOMPARE(f.backend.reloads, before + 2);
    }

    void aPausedFilmIsLeftAlone()
    {
        Fixture f(20ms);
        f.plays(u"null"_s);
        f.backend.setPaused(true);
        const int before = f.backend.reloads;
        QTest::qWait(100);
        QCOMPARE(f.backend.reloads, before);
    }

    void nothingIsTriedWithoutAFilm()
    {
        Fixture f(20ms);
        f.plays(u"null"_s);
        f.watch.stop();
        QVERIFY(!f.watch.isLost());
        f.plays(u"null"_s);
        f.report(kOnlyAlsa);
        QTest::qWait(100);
        QCOMPARE(f.backend.reloads, 0);
        QVERIFY(!f.watch.isLost());
        f.watch.start();
        f.plays(u"null"_s);
        QVERIFY(f.watch.isLost());
    }

    void silenceByChoiceIsNoLoss()
    {
        FakeBackend backend;
        SoundOutputWatch watch(20ms);
        watch.follow(&backend, u"null"_s);
        watch.start();
        QCOMPARE(backend.observed, QStringList());
        watch.propertyChanged(u"current-ao"_s, u"null"_s);
        QVERIFY(!watch.isLost());
    }
};

QTEST_GUILESS_MAIN(SoundOutputWatchTest)
#include "tst_sound_output_watch.moc"
