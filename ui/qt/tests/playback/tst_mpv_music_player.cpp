#include "playback/encoded_track_streams.h"
#include "playback/mpv_music_player.h"

#include "fake_music_backend.h"

#include <QSet>
#include <QTest>

#include <memory>
#include <tuple>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::playback;

namespace {

client::PlayerItem item(client::ItemId id, double start = 0)
{
    return {.id = id, .url = "https://media.baander.app/" + std::to_string(id), .start = start};
}

/** The player over two backends in memory, and all it reports. */
struct Fixture
{
    Fixture()
    {
        auto first = std::make_unique<FakeMusicBackend>();
        auto second = std::make_unique<FakeMusicBackend>();
        main = first.get();
        beside = second.get();
        player.setBackend(std::move(first));
        player.setSecondBackend(std::move(second));
        player.setAudioDriver(u"pipewire"_s);
        player.setHandlers({
            .started = [this](client::ItemId id) { note(u"started %1"_s.arg(id)); },
            .settled = [this](client::ItemId id) { note(u"settled %1"_s.arg(id)); },
            .ended = [this](client::ItemId id, client::PlayerEnd end) { note(u"ended %1 %2"_s.arg(id).arg(static_cast<int>(end))); },
            .position = [this](client::ItemId id, double seconds) { note(u"position %1 %2"_s.arg(id).arg(seconds)); },
            .duration = [this](client::ItemId id, double seconds) { note(u"duration %1 %2"_s.arg(id).arg(seconds)); },
            .sampleRate = [this](client::ItemId id, int rate) { note(u"rate %1 %2"_s.arg(id).arg(rate)); },
            .pauseChanged = [this](client::ItemId id, bool paused) { note(u"pause %1 %2"_s.arg(id).arg(paused)); },
            .waitingChanged = [this](client::ItemId id, bool waiting) { note(u"waiting %1 %2"_s.arg(id).arg(waiting)); },
            .exactnessChanged = [this] { ++exactnessChanges; },
            .outputsChanged = [this](std::vector<client::AudioOutput> found) { outputs = std::move(found); },
            .bufferWanted = [this](client::BufferId id) { note(u"wanted %1"_s.arg(id)); },
            .bufferGrew = [this](client::BufferId id) { note(u"grew %1"_s.arg(id)); },
            .bufferFailed = [this](client::BufferId id) { note(u"lost %1"_s.arg(id)); },
        });
    }

    void note(const QString &event) { events.append(event); }
    /** What was reported since the last call. */
    QStringList take()
    {
        QCoreApplication::processEvents();
        return std::exchange(events, {});
    }

    QStringList events;
    int exactnessChanges = 0;
    std::vector<client::AudioOutput> outputs;
    MpvMusicPlayer player;
    FakeMusicBackend *main = nullptr;
    FakeMusicBackend *beside = nullptr;
};

} // namespace

class MpvMusicPlayerTest : public QObject
{
    Q_OBJECT

private slots:
    void itemsStartAfterTheCommandAndFollowEachOther()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), false));
        QVERIFY(f.player.append(item(2)));
        QCOMPARE(f.events, QStringList());
        QCOMPARE(f.take(), QStringList({u"started 1"_s, u"settled 1"_s}));
        QCOMPARE(f.main->playlistUrls(), QStringList({u"https://media.baander.app/1"_s, u"https://media.baander.app/2"_s}));
        f.main->emitPosition(3);
        f.main->emitDuration(30);
        // mpv knows the next item's duration before it says that the item is open.
        f.main->emitAdvance(40);
        f.main->emitPosition(1);
        QCOMPARE(f.take(), QStringList({u"position 1 3"_s, u"duration 1 30"_s, u"ended 1 0"_s, u"started 2"_s, u"duration 2 40"_s,
                                        u"position 2 1"_s}));
    }

    void anEventNamesTheItemItBelongsTo()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), false));
        QVERIFY(f.player.append(item(2)));
        std::ignore = f.take();
        const qint64 following = f.main->playlist.at(1).id;
        // mpv moves on just as the items behind the current one are dropped.
        f.player.dropFollowing();
        emit f.main->fileLoaded(following);
        QCOMPARE(f.take(), QStringList{u"started 2"_s});

        QVERIFY(f.player.open(item(3, 20), true));
        // Until the new item is open, mpv's position is that of the former one.
        f.main->emitPosition(99);
        emit f.main->endFile(u"eof"_s, following);
        QCOMPARE(f.events, QStringList());
        QCOMPARE(f.take(), QStringList({u"started 3"_s, u"settled 3"_s}));
        QCOMPARE(f.main->loads.last().start, 20.0);
        QVERIFY(f.main->loads.last().paused);
    }

    void anEndSaysWhy()
    {
        Fixture f;
        for (const auto &[reason, expected] : {std::pair{u"error"_s, u"ended 1 1"_s}, {u"no-output"_s, u"ended 1 2"_s}}) {
            QVERIFY(f.player.open(item(1), false));
            std::ignore = f.take();
            f.main->emitFinished(reason);
            QCOMPARE(f.take(), QStringList{expected});
        }
        QVERIFY(f.player.open(item(1), false));
        std::ignore = f.take();
        f.player.close(1);
        QCOMPARE(f.take(), QStringList());
    }

    void anItemWhoseAddressIsAPlaylistPlaysItsEntries()
    {
        Fixture f;
        f.main->outcome = u"silent"_s;
        QVERIFY(f.player.open(item(1), false));
        QVERIFY(f.player.append(item(2)));
        f.main->outcome = u"loaded"_s;
        f.main->emitRedirect({u"https://radio.baander.app/a"_s, u"https://radio.baander.app/b"_s});
        QCOMPARE(f.take(), QStringList({u"started 1"_s, u"settled 1"_s}));
        f.main->emitPosition(4);
        QCOMPARE(f.take(), QStringList{u"position 1 4"_s});
        // The item ends with the last of them.
        f.main->emitAdvance();
        QCOMPARE(f.take(), QStringList{u"started 1"_s});
        f.main->emitAdvance();
        QCOMPARE(f.take(), QStringList({u"ended 1 0"_s, u"started 2"_s}));
    }

    void anItemWhosePlaylistIsEmptyFails()
    {
        Fixture f;
        f.main->outcome = u"silent"_s;
        QVERIFY(f.player.open(item(1), false));
        f.main->emitRedirect({});
        QCOMPARE(f.take(), QStringList{u"ended 1 1"_s});
    }

    void onlyAPauseThatNobodyCommandedIsReported()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), true));
        f.player.setPaused(1, false);
        std::ignore = f.take();
        f.player.setPaused(1, true);
        f.player.setPaused(1, false);
        // libmpv reports each of these later, when another one may have followed.
        emit f.main->pauseChanged(true);
        QCOMPARE(f.take(), QStringList());
        f.main->setPaused(true);
        QCOMPARE(f.take(), QStringList{u"pause 1 1"_s});
    }

    void theItemBesideTakesThePlaceOfTheCurrentOne()
    {
        Fixture f;
        QVERIFY(!f.player.openBeside(item(9)));
        QVERIFY(f.player.open(item(1), false));
        f.player.setVolume(0.5);
        client::PlayerItem next = item(2);
        next.level = 0;
        QVERIFY(f.player.openBeside(next));
        QCOMPARE(f.beside->volume(), 0.0);
        std::ignore = f.take();
        f.player.setLevel(1, 0.5);
        f.player.setLevel(2, 0.5);
        QCOMPARE(f.main->volume(), 25.0);
        QCOMPARE(f.beside->volume(), 25.0);

        f.player.close(1);
        QCOMPARE(f.main->stopCount, 1);
        QCOMPARE(f.main->volume(), 50.0);
        QVERIFY(f.player.append(item(3)));
        QCOMPARE(f.beside->playlist.size(), 2);
        f.beside->emitPosition(7);
        QCOMPARE(f.player.position(2), 7.0);
        QCOMPARE(f.take(), QStringList{u"position 2 7"_s});
    }

    void eachEntryNamesItsOwnSound()
    {
        Fixture f;
        client::PlayerItem processed = item(1);
        processed.sound = {client::Gain{.factor = 0.5}};
        QVERIFY(f.player.open(processed, false));
        QVERIFY(f.player.append(item(2)));
        QVERIFY(f.player.openBeside(item(3)));
        const QString own = f.main->audioFilter();
        QVERIFY(own.startsWith(u"@baander:lavfi=[baander_sound=key="_s));
        const QString next = f.main->playlist.at(1).audioFilter;
        QVERIFY(next.startsWith(u"@baander:lavfi=[baander_sound=key="_s));
        QCOMPARE(QSet<QString>({own, next, f.beside->audioFilter()}).size(), 3);
        QCOMPARE(f.main->initializedOptions.value(u"playlist-inherit-options"_s), u"yes"_s);
        std::ignore = f.take();

        // A change of the sound is no matter of mpv's.
        f.main->propertyWrites.clear();
        const qsizetype commands = f.main->commands.size();
        f.player.setSound(1, {client::Gain{.factor = 0.25}, client::Limiter{.limit = 0.9}});
        f.player.setSound(2, {});
        f.player.seek(1, 3);
        f.main->emitAdvance();
        QCOMPARE(f.main->audioFilter(), next);
        QVERIFY(f.main->propertyWrites.isEmpty());
        QCOMPARE(f.main->commands.size(), commands);
    }

    void theBitPerfectModeHasNoFilterAndTheEntrySaysSo()
    {
        Fixture f;
        f.player.setExclusive(true);
        QVERIFY(f.player.open(item(1), false));
        // Otherwise a filter that comes later would stay for all entries behind this one.
        QVERIFY(!f.main->loads.last().audioFilter.isNull());
        QCOMPARE(f.main->loads.last().audioFilter, QString());
        QVERIFY(f.player.append(item(2)));
        QVERIFY(f.main->commands.last().last().endsWith(u",af=%0%"_s));
        f.player.setExclusive(false);
        // mpv has not opened the entry, so the option would be that of all entries.
        QCOMPARE(f.main->audioFilter(), QString());
        std::ignore = f.take();
        QVERIFY(f.main->audioFilter().startsWith(u"@baander:"_s));

        f.player.setExclusive(true);
        QCOMPARE(f.main->audioFilter(), QString());
        f.player.setExclusive(false);
        // The next one was added for the other mode.
        f.main->emitAdvance();
        QVERIFY(f.main->audioFilter().startsWith(u"@baander:"_s));
    }

    void theSpectrumIsNoMatterOfMpvs()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), false));
        std::ignore = f.take();
        f.main->propertyWrites.clear();
        QObject viewer;
        f.player.analysis().watch(&viewer);
        f.player.analysis().unwatch(&viewer);
        QVERIFY(f.main->propertyWrites.isEmpty());
    }

    void aFilterThatReachesTheNextSongIsPutRight()
    {
        Fixture f;
        f.player.setExclusive(true);
        QVERIFY(f.player.open(item(1), false));
        QVERIFY(f.player.append(item(2)));
        std::ignore = f.take();
        f.player.setExclusive(false);
        // mpv moves on, and its events are still on their way when the mode changes back.
        const QList<FakeMusicBackend::Entry> entries = f.main->playlist;
        f.main->current = 1;
        f.main->properties.insert(u"af"_s, entries.at(1).audioFilter);
        f.player.setExclusive(true);
        f.player.setExclusive(false);
        const QString ofTheFirst = f.main->audioFilter();
        emit f.main->endFile(u"eof"_s, entries.at(0).id);
        emit f.main->fileLoaded(entries.at(1).id);
        QVERIFY(f.main->audioFilter().startsWith(u"@baander:"_s));
        QVERIFY(f.main->audioFilter() != ofTheFirst);
    }

    void soundIsLaterThanThePictureAndExactWithoutProcessing()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), false));
        f.player.setAudioDelay(1, -0.25);
        QCOMPARE(f.main->properties.value(u"audio-delay"_s).toString(), u"-0.250"_s);
        f.main->setAudioFormat(u"s16"_s, 44100);
        QCOMPARE(f.take(), QStringList({u"rate 1 44100"_s, u"started 1"_s, u"settled 1"_s}));
        QVERIFY(!f.player.isExact(1));
        f.player.setExclusive(true);
        QVERIFY(f.player.isExact(1));
        f.player.setVolume(0.5);
        QVERIFY(!f.player.isExact(1));
    }

    void anItemThatWaitsForDataSaysSo()
    {
        Fixture f;
        QVERIFY(f.player.open(item(1), false));
        f.main->setPausedForCache(true);
        QCOMPARE(f.take(), QStringList({u"waiting 1 1"_s, u"started 1"_s, u"waiting 1 1"_s, u"settled 1"_s}));
        f.main->setPausedForCache(false);
        QCOMPARE(f.take(), QStringList{u"waiting 1 0"_s});
    }

    void theOutputsAreThoseOfTheDriver()
    {
        Fixture f;
        const auto device = [](const QString &name, const QString &label) {
            return QVariantMap{{u"name"_s, name}, {u"description"_s, label}};
        };
        f.main->properties.insert(u"audio-device-list"_s, QVariantList{
            device(u"auto"_s, u"Autoselect device"_s), device(u"pipewire/usb"_s, u"Headphones"_s),
            device(u"pipewire/hdmi"_s, {}), device(u"alsa/usb"_s, u"Headphones"_s)});
        f.player.followOutputs();
        QVERIFY(f.outputs.empty());
        std::ignore = f.take();
        const std::vector<client::AudioOutput> expected{{.name = "pipewire/usb", .label = "Headphones"},
                                                        {.name = "pipewire/hdmi", .label = "pipewire/hdmi"}};
        QVERIFY(f.outputs == expected);
    }

    void aBufferIsReadWhileItArrives()
    {
        Fixture f;
        QVERIFY(f.player.open({.id = 1, .url = {}, .buffer = 5}, false));
        const QString url = f.main->loadedUrl;
        QVERIFY(EncodedTrackStreams::handles(url));
        std::ignore = f.take();
        const auto stream = f.main->streamOpener(url);
        QVERIFY(stream != nullptr);
        QVERIFY(f.main->streamOpener(url) != nullptr);
        QCOMPARE(f.events, QStringList());
        QCOMPARE(f.take(), QStringList{u"wanted 5"_s});
        QCOMPARE(stream->size(), -1);

        const auto fill = [&f](const QByteArray &bytes) {
            const auto sink = std::dynamic_pointer_cast<core::QtHttpSink>(f.player.fillBuffer(5));
            sink->write(bytes);
        };
        QByteArray bytes(10, '\0');
        fill("lost");
        // A request that starts again starts at the beginning.
        fill("sound");
        QCOMPARE(f.take(), QStringList({u"grew 5"_s, u"grew 5"_s}));
        QCOMPARE(stream->read(bytes.data(), bytes.size()), 5);
        QCOMPARE(bytes.first(5), "sound");
        f.player.endBuffer(5, true);
        QCOMPARE(stream->read(bytes.data(), bytes.size()), 0);
        QCOMPARE(stream->size(), 5);

        // An item that begins further on needs the whole of it.
        QVERIFY(f.player.open({.id = 2, .url = {}, .buffer = 6, .start = 30}, false));
        const auto cut = f.main->streamOpener(f.main->loadedUrl);
        f.player.endBuffer(6, false);
        QCOMPARE(cut->size(), -1);
        QCOMPARE(cut->read(bytes.data(), bytes.size()), -1);
        f.player.dropBuffer(6);
        QVERIFY(f.main->streamOpener(f.main->loadedUrl) == nullptr);
    }
};

QTEST_GUILESS_MAIN(MpvMusicPlayerTest)
#include "tst_mpv_music_player.moc"
