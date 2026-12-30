#include "app_qml_fixture.h"

#include "app/member_client.h"

#include <QQmlEngineExtensionPlugin>
#include <QRandomGenerator>
#include <QUrlQuery>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)

namespace {

QString place(const LoadedQml &loaded)
{
    QQuickItem *item = loaded.window->activeFocusItem();
    QStringList names;
    for (QQuickItem *one = item; one != nullptr; one = one->parentItem()) if (!one->objectName().isEmpty()) names.append(one->objectName());
    return names.join(u" < "_s);
}

QJsonObject spokenListening(bool begun)
{
    if (!begun) return {{u"position"_s, QJsonValue::Null}, {u"finishedAt"_s, QJsonValue::Null}, {u"speed"_s, QJsonValue::Null}, {u"updatedAt"_s, QJsonValue::Null}};
    return {{u"position"_s, QJsonObject{{u"file"_s, u"f1"_s}, {u"offsetMs"_s, 0}, {u"timeMs"_s, 600000}}}, {u"finishedAt"_s, QJsonValue::Null},
            {u"speed"_s, 1.25}, {u"updatedAt"_s, QDateTime::currentDateTimeUtc().toString(Qt::ISODate)}};
}
QJsonObject bookJson(int i, bool detail)
{
    QJsonObject book{{u"publicId"_s, u"book-%1"_s.arg(i)}, {u"title"_s, u"Book %1"_s.arg(i)}, {u"subtitle"_s, QJsonValue::Null}, {u"authors"_s, QJsonArray{u"Ellen Winther"_s}},
        {u"narrators"_s, QJsonArray{u"Helle Virkner"_s}}, {u"series"_s, u"Tides"_s}, {u"seriesPlace"_s, u"%1"_s.arg(i)}, {u"year"_s, 2019}, {u"durationMs"_s, 7200000},
        {u"coverUrl"_s, QJsonValue::Null}, {u"available"_s, true}, {u"libraryPublicId"_s, u"shelf"_s}, {u"listening"_s, spokenListening(i % 2 == 0)}};
    if (!detail) return book;
    QJsonArray chapters;
    for (int c = 0; c < 20; ++c) chapters.append(QJsonObject{{u"title"_s, u"Part %1"_s.arg(c)}, {u"startMs"_s, c * 360000}, {u"endMs"_s, (c + 1) * 360000}});
    book[u"publisher"_s] = u"Harbour"_s;
    book[u"description"_s] = u"A keeper hears a bell."_s;
    book[u"files"_s] = QJsonArray{QJsonObject{{u"publicId"_s, u"f1"_s}, {u"startMs"_s, 0}, {u"durationMs"_s, 7200000}}};
    book[u"chapters"_s] = chapters;
    return book;
}
QJsonObject episodeJson(int i)
{
    return {{u"publicId"_s, u"talk-%1"_s.arg(i)}, {u"title"_s, u"Talk %1"_s.arg(i)}, {u"show"_s, QJsonObject{{u"publicId"_s, u"talk"_s}, {u"title"_s, u"Harbour Talk"_s}}},
            {u"publishedOn"_s, u"2026-12-20"_s}, {u"season"_s, QJsonValue::Null}, {u"number"_s, i}, {u"durationMs"_s, 3480000}, {u"coverUrl"_s, QJsonValue::Null},
            {u"libraryPublicId"_s, u"shelf"_s}, {u"listening"_s, spokenListening(i % 2 == 0)}};
}
QJsonObject stationJson(int i)
{
    return {{u"publicId"_s, u"station-%1"_s.arg(i)}, {u"name"_s, u"Station %1"_s.arg(i)}, {u"country"_s, u"Denmark"_s}, {u"genres"_s, QJsonArray{u"Jazz"_s}}, {u"streams"_s, QJsonArray{}}};
}
/** The first part of a list whose next parts cannot be read. */
LocalHttpServer::Response brokenList(QJsonObject (*make)(int), const QUrlQuery &query)
{
    if (query.queryItemValue(u"page"_s).toInt() > 1 || query.queryItemValue(u"offset"_s).toInt() > 0) return jsonResponse(500, {});
    QJsonArray rows;
    for (int i = 0; i < 14; ++i) rows.append(make(i));
    return jsonResponse(200, QJsonObject{{u"data"_s, rows}, {u"meta"_s, QJsonObject{{u"current_page"_s, 1}, {u"last_page"_s, 2}, {u"total"_s, 28}}}});
}

LocalHttpServer::Response householdHandler(const LocalHttpServer::Request &request)
{
    const auto data = [](const QJsonValue &value) { return jsonResponse(200, QJsonObject{{u"data"_s, value}}); };
    const auto list = [](const QJsonArray &rows) {
        return jsonResponse(200, QJsonObject{{u"data"_s, rows}, {u"meta"_s, QJsonObject{{u"current_page"_s, 1}, {u"last_page"_s, 1}, {u"per_page"_s, 100}, {u"total"_s, rows.size()}}}});
    };
    const QString path = request.path;
    const QUrlQuery query(QUrl(QString::fromUtf8(request.target)));
    // What the search cannot ask for, and an episode whose mark is not saved.
    if (path == u"/api/artists/"_s && query.hasQueryItem(u"q"_s)) return jsonResponse(500, {});
    if (path == u"/api/podcasts/episodes/talk-1/finished"_s) return jsonResponse(500, {});
    if (path == u"/api/libraries"_s) {
        QJsonArray rows;
        for (const QString &type : {u"music"_s, u"movie"_s, u"tv_show"_s, u"audiobook"_s, u"podcast"_s}) rows.append(QJsonObject{{u"publicId"_s, type}, {u"name"_s, type}, {u"type"_s, type}});
        return data(rows);
    }
    if (path == u"/api/albums/"_s) {
        QJsonArray rows;
        for (int i = 0; i < 40; ++i) { QJsonObject one = albumJson(); one[u"publicId"_s] = u"album-%1"_s.arg(i); one[u"title"_s] = QString(QChar(u'A' + i / 2)) + u" album %1"_s.arg(i); rows.append(one); }
        return list(rows);
    }
    if (path.startsWith("/api/albums/")) {
        QJsonObject one = albumJson();
        QJsonArray songs;
        for (int i = 0; i < 12; ++i) songs.append(songJson(u"song-%1"_s.arg(i), u"Song %1"_s.arg(i)));
        one[u"songs"_s] = songs;
        return data(one);
    }
    if (path == u"/api/songs/"_s) {
        QJsonArray songs;
        for (int i = 0; i < 40; ++i) songs.append(songJson(u"song-%1"_s.arg(i), u"Song %1"_s.arg(i)));
        return jsonResponse(200, QJsonObject{{u"data"_s, songs}, {u"meta"_s, QJsonObject{{u"has_next_page"_s, false}, {u"next_cursor"_s, QJsonValue::Null}}}});
    }
    if (path == u"/api/artists/"_s) {
        QJsonArray rows;
        for (int i = 0; i < 20; ++i) rows.append(QJsonObject{{u"publicId"_s, u"artist-%1"_s.arg(i)}, {u"name"_s, u"Artist %1"_s.arg(i)}});
        return list(rows);
    }
    if (path.startsWith("/api/artists/")) return data(QJsonObject{{u"publicId"_s, u"artist-1"_s}, {u"name"_s, u"Artist 1"_s}});
    if (path == u"/api/genres/"_s) return data(QJsonArray{QJsonObject{{u"publicId"_s, u"g1"_s}, {u"name"_s, u"Ambient"_s}, {u"slug"_s, u"ambient"_s}}, QJsonObject{{u"publicId"_s, u"g2"_s}, {u"name"_s, u"Techno"_s}, {u"slug"_s, u"techno"_s}}});
    if (path == u"/api/user/songs/loved"_s) return list(QJsonArray{songJson(u"song-1"_s, u"Song 1"_s)});
    if (path == u"/api/user/artists/loved"_s) return list(QJsonArray{});
    if (path == u"/api/movies/discovery"_s) {
        const QJsonObject genre{{u"slug"_s, u"sci-fi"_s}, {u"name"_s, u"Science Fiction"_s}};
        QJsonObject counted = genre; counted[u"count"_s] = 3;
        return data(QJsonObject{{u"recentlyAdded"_s, QJsonArray{movieJson(u"movie-arrival"_s, u"Arrival"_s, 120.0), movieJson(u"movie-dune"_s, u"Dune"_s, 0.0)}}, {u"genres"_s, QJsonArray{counted}}});
    }
    const auto episode = [](int number) {
        const int season = (number - 1) / 6 + 1;
        return QJsonObject{
            {u"publicId"_s, u"episode-%1"_s.arg(number)}, {u"name"_s, u"Part %1"_s.arg(number)}, {u"seriesPublicId"_s, u"series-1"_s}, {u"seriesName"_s, u"Severance"_s},
            {u"seasonPublicId"_s, u"season-%1"_s.arg(season)}, {u"seasonNumber"_s, season}, {u"episodeNumber"_s, (number - 1) % 6 + 1},
            {u"videos"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"video-%1"_s.arg(number)}, {u"duration"_s, 1500}}}}};
    };
    if (path == u"/api/tv/series/series-1/episodes"_s) {
        QJsonArray rows;
        for (int i = 1; i <= 12; ++i) rows.append(episode(i));
        return list(rows);
    }
    if (path == u"/api/tv/series/series-1"_s) {
        return data(QJsonObject{{u"publicId"_s, u"series-1"_s}, {u"name"_s, u"Severance"_s}, {u"overview"_s, u"People work."_s},
            {u"seasons"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"season-1"_s}, {u"number"_s, 1}}, QJsonObject{{u"publicId"_s, u"season-2"_s}, {u"number"_s, 2}}}}});
    }
    if (path.startsWith("/api/tv/episodes/episode-") && path.count(u'/') == 4) return data(episode(QString(path).remove(u"/api/tv/episodes/episode-"_s).toInt()));
    if (path == u"/api/user/movies/loved"_s) return list(QJsonArray{});
    if (path == u"/api/tv/series"_s) return list(QJsonArray{QJsonObject{{u"publicId"_s, u"series-1"_s}, {u"name"_s, u"Severance"_s}}, QJsonObject{{u"publicId"_s, u"series-2"_s}, {u"name"_s, u"Silo"_s}}});
    if (path == u"/api/user/continue-listening"_s) return list(QJsonArray{bookJson(0, false), bookJson(2, false)});
    if (path == u"/api/audiobooks"_s) { QJsonArray rows; for (int i = 0; i < 15; ++i) rows.append(bookJson(i, false)); return list(rows); }
    if (path == u"/api/audiobooks/series"_s || path == u"/api/audiobooks/authors"_s) {
        return list(QJsonArray{QJsonObject{{u"name"_s, u"Tides"_s}, {u"bookCount"_s, 3}, {u"coverUrl"_s, QJsonValue::Null}, {u"authors"_s, QJsonArray{u"Ellen Winther"_s}}}});
    }
    if (path.startsWith("/api/audiobooks/book-")) return data(bookJson(QString(path).remove(u"/api/audiobooks/book-"_s).section(u'/', 0, 0).toInt(), true));
    if (path.startsWith("/api/spoken-items/")) {
        QJsonArray chapters;
        for (int c = 0; c < 20; ++c) chapters.append(QJsonObject{{u"title"_s, u"Part %1"_s.arg(c)}, {u"start"_s, c * 360}});
        return data(QJsonObject{{u"publicId"_s, path.section(u'/', 3, 3)}, {u"title"_s, u"A book"_s}, {u"byline"_s, u"Ellen Winther"_s}, {u"duration"_s, 7200},
            {u"files"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"f1"_s}, {u"start"_s, 0}, {u"duration"_s, 7200}}}}, {u"chapters"_s, chapters}});
    }
    if (path == u"/api/podcasts/shows"_s) return list(QJsonArray{QJsonObject{{u"publicId"_s, u"talk"_s}, {u"title"_s, u"Harbour Talk"_s}, {u"author"_s, u"Coast"_s}, {u"episodeCount"_s, 0}, {u"coverUrl"_s, QJsonValue::Null}, {u"libraryPublicId"_s, u"shelf"_s}}});
    if (path == u"/api/user/continue-listening/episodes"_s) return list(QJsonArray{});
    if (path == u"/api/podcasts/episodes"_s || path == u"/api/podcasts/shows/talk/episodes"_s) return brokenList(episodeJson, query);
    if (path == u"/api/radio/countries"_s) return data(QJsonArray{QJsonObject{{u"code"_s, u"DK"_s}, {u"name"_s, u"Denmark"_s}, {u"station_count"_s, 28}}});
    if (path == u"/api/radio/subscriptions"_s) return data(QJsonArray{QJsonObject{{u"countryCode"_s, u"DK"_s}, {u"sourceId"_s, u"s"_s}, {u"lastSyncedAt"_s, u"2026-12-29T10:00:00Z"_s}}});
    if (path == u"/api/radio/starred"_s) return data(QJsonArray{});
    if (path == u"/api/radio/stations"_s) return brokenList(stationJson, query);
    if (path.startsWith("/api/podcasts/shows/")) return data(QJsonObject{{u"publicId"_s, u"talk"_s}, {u"title"_s, u"Harbour Talk"_s}, {u"author"_s, u"Coast"_s}, {u"episodeCount"_s, 0}, {u"choice"_s, QJsonObject{{u"oldestFirst"_s, false}, {u"speed"_s, QJsonValue::Null}}}});
    return mediaFixtureHandler(request);
}

/** Why nobody can go on with a remote from the item that has the focus, or nothing. */
QString focusProblem(const LoadedQml &loaded)
{
    QQuickItem *item = loaded.window->activeFocusItem();
    if (item == nullptr) return u"nothing has the focus"_s;
    const QString at = QString::fromLatin1(item->metaObject()->className()).section(u'_', 0, 0) + u" in "_s + place(loaded);
    if (!item->isVisible()) return u"hidden: "_s + at;
    if (!item->isEnabled()) return u"disabled: "_s + at;
    // These take the keys without a ring: the film, a page that loads, and lyrics that scroll.
    if (item->property("loading").toBool() || QStringList{u"playerPicture"_s, u"playerVolume"_s, u"nowPlayingPlainLyrics"_s}.contains(item->objectName())) return {};
    const auto *ring = qobject_cast<QQuickItem *>(QQmlProperty::read(item, u"focusRing"_s).value<QObject *>());
    if (ring == nullptr || !ring->isVisible()) return u"without a ring: "_s + at;
    const QPointF middle = item->mapRectToScene(QRectF(0, 0, item->width(), item->height())).center();
    if (!QRectF(0, 0, loaded.window->width(), loaded.window->height()).contains(middle)) return u"outside of the screen: "_s + at;
    // The layers that lie over the pages, the highest first.
    for (const QString &above : {u"railPinEntry"_s, u"tvSendFailureOverlay"_s, u"tvPromptOverlay"_s, u"signOutPrompt"_s, u"rootPinApprovalScreen"_s}) {
        const auto *layer = qobject_cast<QQuickItem *>(loaded.child(above));
        if (layer == nullptr || !layer->isVisible()) continue;
        return layer->isAncestorOf(item) ? QString() : u"below "_s + above + u": "_s + at;
    }
    return {};
}

QJsonObject mediaOf(const QString &kind)
{
    if (kind == u"song"_s) return {{u"kind"_s, kind}, {u"publicId"_s, u"song-1"_s}};
    if (kind == u"spoken"_s) return {{u"kind"_s, kind}, {u"publicId"_s, u"book-3"_s}};
    return {{u"kind"_s, u"video"_s}, {u"publicId"_s, u"video-movie-dune"_s},
            {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-dune"_s}}}};
}

/** Alice, who uses the TV, and Bob, in front of the pages of a server with something of every kind. */
struct Household
{
    Household() : server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}})
    {
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        server.extraHandler = [](const LocalHttpServer::Request &request) { return householdHandler(request); };
        controller.emplace(fixtureOptions(directory.path(), server));
        controller->musicEngine().setLoudnessMeasurer(nullptr);
        controller->musicEngine().setBackend(std::make_unique<FakeMusicBackend>());
    }

    bool open()
    {
        controller->activateMember(u"member-a"_s);
        if (!QTest::qWaitFor([this] { return controller->route() == u"shell"_s; }) || !loadApp(engine, *controller, overlay, loaded)) return false;
        const auto registered = [this](const QString &member) { return controller->liveSessions().session(member) != nullptr && controller->liveSessions().session(member)->isRegistered(); };
        return QTest::qWaitFor([&] { return !controller->mediaKinds().isNull() && registered(u"member-a"_s) && registered(u"member-b"_s); });
    }

    void press(Qt::Key key, int wait = 40)
    {
        QTest::keyClick(loaded.window, key);
        QTest::qWait(wait);
    }
    void openEntry(const QString &id)
    {
        QMetaObject::invokeMethod(loaded.child(u"shellRail"_s), "focusEntry", Q_ARG(QVariant, id));
        press(Qt::Key_Return, 200);
    }
    void type(QByteArrayView digits)
    {
        for (const char digit : digits) QTest::keyClick(loaded.window, digit);
        press(Qt::Key_Return);
    }
    bool hasFocus(const QString &part) const { return place(loaded).split(u" < "_s).contains(part); }
    /** The pages settle within a moment, such as when a list has been read. */
    QString lastingFocusProblem() const
    {
        QTest::qWaitFor([this] { return focusProblem(loaded).isEmpty(); }, 600);
        return focusProblem(loaded);
    }

    QTemporaryDir directory;
    FakeSessionServer server;
    std::optional<AppController> controller;
    QQmlEngine engine;
    OverlayStub overlay;
    LoadedQml loaded;
};

} // namespace

/** What has the focus in the TV mode. Whoever has a remote is stuck where nothing visible has it. */
class TvFocusTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        QString error;
        QVERIFY2(baander::typography::registerBundledFonts(&error), qPrintable(error));
    }

    void aWalkWithRandomKeysNeverLosesTheFocus_data()
    {
        QTest::addColumn<int>("seed");
        QTest::addColumn<bool>("sends");
        const int from = qEnvironmentVariableIntValue("BAANDER_WALK_SEED"), count = qMax(3, qEnvironmentVariableIntValue("BAANDER_WALKS"));
        for (int seed = from; seed < from + count; ++seed) {
            QTest::addRow("%d", seed) << seed << false;
            QTest::addRow("%d, while the household sends", seed) << seed << true;
        }
    }

    /** With sends, phones start something on the TV in between, and Bob has a PIN that is mistyped at times. */
    void aWalkWithRandomKeysNeverLosesTheFocus()
    {
        QFETCH(int, seed);
        QFETCH(bool, sends);
        QRandomGenerator random(static_cast<quint32>(seed));
        Household home;
        if (sends) QVERIFY(home.controller->pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        QVERIFY(home.open());
        constexpr std::array keys{Qt::Key_Left, Qt::Key_Right, Qt::Key_Right, Qt::Key_Up, Qt::Key_Down, Qt::Key_Down, Qt::Key_Return, Qt::Key_Return, Qt::Key_Return,
                                  Qt::Key_Escape, Qt::Key_MediaTogglePlayPause};
        QStringList steps;
        for (int step = 0; step < 150; ++step) {
            if (sends && random.bounded(25) == 0) {
                const QString who = random.bounded(2) == 0 ? u"member-a"_s : u"member-b"_s;
                const QString kind = QStringList{u"song"_s, u"spoken"_s, u"video"_s}.at(random.bounded(3));
                home.server.sendTransferPrepare(who, mediaOf(kind));
                steps.append(who + u" sends a "_s + kind);
                QTest::qWait(100);
            }
            if (home.controller->railPinPromptOpen() && random.bounded(3) == 0) {
                home.type(random.bounded(2) == 0 ? "2468" : "1111");
                steps.append(u"a PIN"_s);
            } else {
                // Signing out ends the walk.
                const bool asks = home.loaded.child(u"signOutPrompt"_s)->property("open").toBool();
                const Qt::Key key = asks ? Qt::Key_Escape : keys.at(random.bounded(static_cast<int>(keys.size())));
                steps.append(QVariant::fromValue(key).toString().sliced(4) + u" on "_s + place(home.loaded).section(u" < "_s, 0, 1));
                home.press(key, random.bounded(4) == 0 ? 50 : 4);
            }
            const QString problem = home.lastingFocusProblem();
            QVERIFY2(problem.isEmpty(), qPrintable(u"step %1, %2: %3\n  after %4"_s.arg(step).arg(home.controller->route(), problem, steps.last(qMin(8, steps.size())).join(u"\n        "_s))));
        }
    }

    void everythingOnAPageIsReachedWithTheArrows_data()
    {
        QTest::addColumn<QString>("entry");
        QTest::addColumn<QStringList>("wanted");
        QTest::addRow("what a search finds and cannot find") << u"search"_s << QStringList{u"searchKeyboard"_s, u"searchKind-albums"_s, u"searchFailure"_s,
            u"searchKind-shows"_s, u"searchKind-episodes"_s, u"searchKind-books"_s, u"searchKind-bookSeries"_s, u"searchKind-stations"_s};
        QTest::addRow("the episodes of a show, their marks and those that are missing") << u"podcasts"_s << QStringList{u"podcastOrder"_s, u"episode-talk-3"_s, u"episodeMark"_s, u"readOn"_s};
        QTest::addRow("the stations of a country and those that are missing") << u"radio"_s << QStringList{u"way-countries"_s, u"rowRest"_s};
    }

    void everythingOnAPageIsReachedWithTheArrows()
    {
        QFETCH(QString, entry);
        QFETCH(QStringList, wanted);
        QRandomGenerator random(1);
        Household home;
        QVERIFY(home.open());
        home.openEntry(entry);
        if (entry == u"search"_s) home.press(Qt::Key_A, 600);
        if (entry == u"podcasts"_s) {
            // The only row besides the newest episodes has the shows.
            home.press(Qt::Key_Down);
            home.press(Qt::Key_Return, 400);
        }
        constexpr std::array keys{Qt::Key_Left, Qt::Key_Right, Qt::Key_Right, Qt::Key_Up, Qt::Key_Down, Qt::Key_Down};
        for (int step = 0; step < 3000 && !wanted.isEmpty(); ++step) {
            const QStringList at = place(home.loaded).split(u" < "_s);
            wanted.removeIf([&at](const QString &name) { return at.contains(name); });
            home.press(keys.at(random.bounded(static_cast<int>(keys.size()))), 1);
            const QString problem = home.lastingFocusProblem();
            QVERIFY2(problem.isEmpty(), qPrintable(problem));
        }
        QVERIFY2(wanted.isEmpty(), qPrintable(u"not reached: "_s + wanted.join(u", "_s)));
    }

    void afterAFilmItsPageHasTheFocus()
    {
        Household home;
        QVERIFY(home.open());
        home.openEntry(u"movies"_s);
        home.press(Qt::Key_Return, 200);
        const QString before = place(home.loaded);
        home.press(Qt::Key_Return, 300);
        QVERIFY(home.controller->playerOpen());
        QVERIFY(home.hasFocus(u"rootPlayerScreen"_s));
        for (int i = 0; i < 3 && home.controller->playerOpen(); ++i) home.press(Qt::Key_Escape, 200);
        QVERIFY(!home.controller->playerOpen());
        QCOMPARE(home.lastingFocusProblem(), QString());
        QCOMPARE(place(home.loaded), before);
    }

    /** Bob has a PIN and sends a song, which plays behind the question. */
    void aPinIsTypedOverThePageOfWhoSentSomething()
    {
        Household home;
        QVERIFY(home.controller->pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-b"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.controller->sendArbitrator().promptOpen());
        QTRY_VERIFY(home.hasFocus(u"tvPromptOverlay"_s));
        QVERIFY(home.overlay.promptVisible());
        home.press(Qt::Key_Right);
        home.press(Qt::Key_Return);
        QTRY_VERIFY(home.controller->railPinPromptOpen());
        QTRY_VERIFY(home.hasFocus(u"railPinEntry"_s));
        QTRY_COMPARE(home.controller->musicEngine().state(), u"playing"_s);
        QVERIFY(home.hasFocus(u"railPinEntry"_s));

        home.type("1111");
        QVERIFY(!home.controller->railPinErrorMessage().isEmpty());
        QVERIFY(home.hasFocus(u"railPinEntry"_s));
        home.type("2468");
        QTRY_VERIFY(!home.controller->railPinPromptOpen());
        QCOMPARE(home.controller->activeMemberId(), u"member-b"_s);
        QCOMPARE(home.lastingFocusProblem(), QString());
        QVERIFY(home.hasFocus(u"rootAppShell"_s));
    }

    /** Alice sends something back while Bob's PIN is due. The question waits below, and a PIN is not an answer to it. */
    void aQuestionBelowThePinTakesNoKeys()
    {
        Household home;
        QVERIFY(home.controller->pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-b"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.hasFocus(u"tvPromptOverlay"_s));
        home.press(Qt::Key_Right);
        home.press(Qt::Key_Return);
        QTRY_VERIFY(home.hasFocus(u"railPinEntry"_s));
        QTRY_COMPARE(home.controller->musicEngine().state(), u"playing"_s);

        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(u"spoken"_s));
        QTRY_VERIFY(home.controller->sendArbitrator().promptOpen());
        QTest::qWait(200);
        QVERIFY(home.hasFocus(u"railPinEntry"_s));
        home.type("2468");
        QTRY_VERIFY(!home.controller->railPinPromptOpen());
        QVERIFY(home.controller->sendArbitrator().promptOpen());
        QTRY_VERIFY(home.hasFocus(u"tvPromptOverlay"_s));
        QCOMPARE(home.lastingFocusProblem(), QString());
        home.press(Qt::Key_Escape);
        QVERIFY(!home.controller->sendArbitrator().promptOpen());
        QCOMPARE(home.lastingFocusProblem(), QString());
        QCOMPARE(home.controller->musicEngine().state(), u"playing"_s);
    }

    /** What plays has a page of its kind, which changes below the PIN. */
    void afterThePinTheNewPageHasTheFocus()
    {
        Household home;
        QVERIFY(home.controller->pinStore().setPin(u"member-b"_s, u"2468"_s).ok());
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-b"_s, mediaOf(u"spoken"_s));
        QTRY_VERIFY(home.hasFocus(u"tvPromptOverlay"_s));
        home.press(Qt::Key_Right);
        home.press(Qt::Key_Return);
        QTRY_VERIFY(home.hasFocus(u"railPinEntry"_s));
        QTRY_COMPARE(home.controller->nowPlaying().value(u"kind"_s).toString(), u"spoken"_s);
        QTest::qWait(200);
        home.server.sendTransferPrepare(u"member-b"_s, mediaOf(u"song"_s));
        QTRY_COMPARE(home.controller->nowPlaying().value(u"kind"_s).toString(), u"song"_s);
        home.type("2468");
        QTRY_VERIFY(!home.controller->railPinPromptOpen());
        QCOMPARE(home.lastingFocusProblem(), QString());
        QVERIFY2(home.hasFocus(u"songPlayingScreen"_s), qPrintable(place(home.loaded)));
    }

    void withNothingToPlayTheMenuHasTheFocus()
    {
        Household home;
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.hasFocus(u"nowPlayingToggle"_s));
        home.controller->playbackQueue().clear();
        QTRY_VERIFY(home.controller->nowPlaying().value(u"kind"_s).toString().isEmpty());
        QTRY_VERIFY(home.hasFocus(u"shellRail"_s));
        QCOMPARE(home.lastingFocusProblem(), QString());

        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.hasFocus(u"nowPlayingToggle"_s));
    }

    void aSongThatAPhoneStartsLeavesTheOpenPicker()
    {
        Household home;
        QVERIFY(home.open());
        home.openEntry(u"who"_s);
        QTRY_VERIFY(home.hasFocus(u"rootPickerScreen"_s));
        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.controller->musicPlaying());
        QTest::qWait(150);
        QVERIFY(home.hasFocus(u"rootPickerScreen"_s));
        const QString first = place(home.loaded);
        home.press(Qt::Key_Right);
        QVERIFY(place(home.loaded) != first);
        home.press(Qt::Key_Escape, 100);
        QCOMPARE(home.controller->route(), u"shell"_s);
        QCOMPARE(home.lastingFocusProblem(), QString());
    }

    void aSendThatIsDeclinedLeavesWhatPlays_data()
    {
        QTest::addColumn<QString>("kind");
        for (const QString &kind : {u"song"_s, u"spoken"_s, u"video"_s}) QTest::newRow(qPrintable(kind)) << kind;
    }

    void aSendThatIsDeclinedLeavesWhatPlays()
    {
        QFETCH(QString, kind);
        Household home;
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(kind));
        const auto plays = [&] { return home.controller->nowPlaying().value(u"kind"_s) == kind && home.controller->nowPlaying().value(u"playing"_s).toBool(); };
        QTRY_VERIFY(plays());
        home.server.sendTransferPrepare(u"member-b"_s, mediaOf(u"song"_s));
        QTRY_VERIFY(home.controller->sendArbitrator().promptOpen());
        QTRY_VERIFY(home.hasFocus(u"tvPromptOverlay"_s));
        home.press(Qt::Key_Escape, 600);
        QVERIFY(!home.controller->sendArbitrator().promptOpen());
        QVERIFY(plays());
        QCOMPARE(home.controller->activeMemberId(), u"member-a"_s);
        QCOMPARE(home.lastingFocusProblem(), QString());
    }

    void nowPlayingOpensABookOverTheFilmsAndBackLeadsThere()
    {
        Household home;
        QVERIFY(home.open());
        home.server.sendTransferPrepare(u"member-a"_s, mediaOf(u"spoken"_s));
        QTRY_COMPARE(home.controller->nowPlaying().value(u"kind"_s).toString(), u"spoken"_s);
        home.openEntry(u"movies"_s);
        QObject *workspace = home.loaded.child(u"appWorkspace"_s);
        QVERIFY(!workspace->property("nowPlayingOpen").toBool());
        const QString film = place(home.loaded);
        home.openEntry(u"nowPlaying"_s);
        QVERIFY(workspace->property("nowPlayingOpen").toBool());
        QCOMPARE(home.lastingFocusProblem(), QString());

        // The page is open below the music too, where the book began.
        const QList<QQuickItem *> buttons = home.loaded.root->findChildren<QQuickItem *>(u"spokenVolume"_s);
        const auto shown = std::ranges::find_if(buttons, &QQuickItem::isVisible);
        QVERIFY(shown != buttons.end());
        QQuickItem *mute = *shown;
        mute->forceActiveFocus();
        home.press(Qt::Key_Return);
        QVERIFY(home.controller->musicEngine().muted());
        QCOMPARE(mute->property("valueText").toString(), u"Sound off"_s);
        home.press(Qt::Key_Return);
        QVERIFY(!home.controller->musicEngine().muted());

        home.press(Qt::Key_Escape, 100);
        QCOMPARE(workspace->property("section").toString(), u"viewing"_s);
        QCOMPARE(place(home.loaded), film);
    }
};

QTEST_MAIN(TvFocusTest)
#include "tst_tv_focus.moc"
