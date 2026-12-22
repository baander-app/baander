#include "core/playback_authority.h"
#include "core/playback_queue.h"

#include <QJsonObject>
#include <QTest>

#include <utility>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QVariantMap track(const QString &id)
{
    return {{u"publicId"_s, id}, {u"title"_s, u"Title "_s + id}, {u"subtitle"_s, u"Bo & Søn"_s}};
}

QVariantList tracks(const QStringList &ids)
{
    QVariantList result;
    for (const QString &id : ids) result.append(track(id));
    return result;
}

/** A track with a member of each type that JSON has. */
QVariantMap fullTrack()
{
    QVariantMap full = track(u"full"_s);
    full.insert(u"length"_s, 201.44);
    full.insert(u"year"_s, 2024);
    full.insert(u"available"_s, true);
    full.insert(u"artworkUrl"_s, QString());
    full.insert(u"later"_s, QVariantMap{{u"credits"_s, QVariantList{u"Anna Sørensen"_s, 2}}});
    return full;
}

/** Writes down each signal of a queue in the order they come. */
struct Heard
{
    explicit Heard(PlaybackQueue &queue)
    {
        QObject::connect(&queue, &PlaybackQueue::queueChanged, &queue, [this] { signals_.append(u"queue"_s); });
        QObject::connect(&queue, &PlaybackQueue::currentIndexChanged, &queue, [this] { signals_.append(u"index"_s); });
        QObject::connect(&queue, &PlaybackQueue::playingChanged, &queue, [this] { signals_.append(u"playing"_s); });
        QObject::connect(&queue, &PlaybackQueue::nowPlayingRequested, &queue, [this] { signals_.append(u"show"_s); });
        QObject::connect(&queue, &PlaybackQueue::playlistStarted, &queue,
                         [this](const QString &id, const QString &name, const QVariantList &started) {
            signals_.append(u"started %1 %2 %3"_s.arg(id, name).arg(started.size()));
        });
    }

    QStringList take() { return std::exchange(signals_, {}); }

private:
    QStringList signals_;
};

} // namespace

class PlaybackQueueTest : public QObject
{
    Q_OBJECT

private slots:
    void eachChangeSaysWhatItTouched()
    {
        PlaybackQueue queue;
        Heard heard(queue);
        queue.togglePlaying();
        queue.next();
        queue.playAt(1);
        queue.clear();
        QVERIFY(!queue.startPlaylist(u"album"_s, u"Album"_s, {}));
        QCOMPARE(heard.take(), QStringList{});

        QVERIFY(queue.startPlaylist(u"album"_s, u"Album"_s, tracks({u"a"_s, u"b"_s, u"c"_s}), 1));
        QCOMPARE(heard.take(), (QStringList{u"queue"_s, u"index"_s, u"playing"_s, u"started album Album 3"_s, u"show"_s}));
        QCOMPARE(queue.currentTitle(), u"Title b"_s);
        QCOMPARE(queue.currentSubtitle(), u"Bo & Søn"_s);
        QCOMPARE(queue.sourceId(), u"album"_s);
        QCOMPARE(queue.sourceTitle(), u"Album"_s);
        QVERIFY(queue.hasQueue());
        QVERIFY(queue.isPlaying());

        queue.playAt(1);
        QCOMPARE(heard.take(), QStringList{});
        queue.next();
        QCOMPARE(heard.take(), QStringList{u"index"_s});
        queue.next();
        QCOMPARE(heard.take(), QStringList{});
        queue.togglePlaying();
        QCOMPARE(heard.take(), QStringList{u"playing"_s});
        queue.previous();
        QCOMPARE(heard.take(), QStringList{u"index"_s});
        queue.playAt(0);
        QCOMPARE(heard.take(), (QStringList{u"index"_s, u"playing"_s}));
        queue.previous();
        QCOMPARE(heard.take(), QStringList{});

        QVERIFY(!queue.replaceQueue(tracks({u"a"_s}), 1));
        QVERIFY(queue.replaceQueue(queue.queue(), 0));
        QCOMPARE(heard.take(), QStringList{});
        QVERIFY(queue.replaceQueue(tracks({u"a"_s, u"c"_s}), 0));
        QCOMPARE(heard.take(), QStringList{u"queue"_s});
        QVERIFY(queue.replaceQueue(tracks({u"c"_s, u"a"_s}), 0));
        QCOMPARE(heard.take(), (QStringList{u"queue"_s, u"index"_s}));

        queue.restore(u"playlist"_s, u"Playlist"_s, tracks({u"d"_s}), 7);
        QCOMPARE(heard.take(), (QStringList{u"queue"_s, u"index"_s, u"playing"_s}));
        QCOMPARE(queue.currentIndex(), 0);
        QVERIFY(!queue.isPlaying());
        queue.clear();
        QCOMPARE(heard.take(), (QStringList{u"queue"_s, u"index"_s}));
        QCOMPARE(queue.currentTrack(), QVariantMap());
    }

    void tracksComeBackWhole()
    {
        PlaybackQueue queue;
        QVERIFY(queue.startPlaylist(u"album"_s, u"Album"_s, {fullTrack()}));
        QCOMPARE(queue.queue(), QVariantList{fullTrack()});
        QCOMPARE(queue.currentTrack(), fullTrack());
    }

    void anOwnerGetsTheWholeIntent()
    {
        PlaybackAuthority authority;
        QList<PlaybackIntent> asked;
        authority.take(PlaybackAuthority::Owner::Remote, [&asked](const PlaybackIntent &intent) {
            asked.append(intent);
            return true;
        });
        const QJsonObject media{{u"kind"_s, u"video"_s}, {u"viewing"_s, QJsonObject{{u"titleId"_s, u"film"_s}}}};
        int started = 0;
        QVERIFY(authority.offer({.action = PlaybackIntent::Action::Load, .media = media, .tracks = {fullTrack()}, .index = -1,
                                 .value = 12.5, .keepState = true, .title = u"Søen"_s, .start = [&started] { ++started; }}));
        QCOMPARE(asked.size(), 1);
        const PlaybackIntent &intent = asked.first();
        QCOMPARE(intent.action, PlaybackIntent::Action::Load);
        QCOMPARE(intent.media, media);
        QCOMPARE(intent.tracks, QVariantList{fullTrack()});
        QCOMPARE(intent.index, -1);
        QCOMPARE(intent.value, 12.5);
        QVERIFY(intent.keepState);
        QCOMPARE(intent.title, u"Søen"_s);
        intent.start();
        QCOMPARE(started, 1);

        QVERIFY(authority.offer({.action = PlaybackIntent::Action::Pause}));
        QVERIFY(asked.last().media.isEmpty());
        QVERIFY(!asked.last().start);

        const PlaybackAuthority::Driver without(nullptr);
        QVERIFY(authority.offer({.action = PlaybackIntent::Action::Pause}));
        const PlaybackAuthority::Driver driver(&authority);
        QVERIFY(!authority.offer({.action = PlaybackIntent::Action::Pause}));
    }
};

QTEST_GUILESS_MAIN(PlaybackQueueTest)
#include "tst_playback_queue.moc"
