import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "MoviesAndTv"
    when: windowShown
    /** Beside the rail in the large size on a 4:3, a 16:9 and a 21:9 screen, and on a 16:9 one in the normal and the small size. */
    readonly property var pageSizes: [[964, 972], [1476, 972], [2116, 972], [2116, 1332], [2628, 1620]]
    width: 1920
    height: 1080

    Facts { id: facts }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function activeFocusLeaves(item) {
        let count = 0;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += activeFocusLeaves(children[i]);
        if (item.activeFocus === true && count === 0) count = 1;
        return count;
    }

    function visibleFocusRings(item) {
        let count = 0;
        if (item.focusRing !== undefined && item.focusRing !== null && item.focusRing.visible === true) count += 1;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += visibleFocusRings(children[i]);
        return count;
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function resumableMovie() {
        return {
            publicId: "movie-arrival",
            title: "Arrival",
            year: 2016,
            runtime: 116,
            rating: 7.6,
            overview: "A linguist learns an alien language.",
            posterUrl: "image://sized/poster",
            backdropUrl: "image://sized/backdrop",
            genres: [{ slug: "sci-fi", name: "Science Fiction" }],
            videos: [
                {
                    publicId: "video-arrival",
                    duration: 6960,
                    positionSeconds: 2525,
                    source: { kind: "file", format: null, menu: false, playable: true, unavailableReason: null }
                },
                {
                    publicId: "video-arrival-extra",
                    duration: 6900,
                    positionSeconds: 0,
                    source: { kind: "file", format: null, menu: false, playable: true, unavailableReason: null }
                }
            ],
            defaultVideoPublicId: "video-arrival",
            watched: false,
            progress: 0.36
        };
    }

    function sampleCredits() {
        return [
            { publicId: "credit-1", personPublicId: "person-1", name: "Amy Adams", profileUrl: "",
              role: { role: "cast", job: "Actor", characterName: "Louise Banks", department: "Acting" } },
            { publicId: "credit-2", personPublicId: "person-2", name: "Jeremy Renner", profileUrl: "",
              role: { role: "cast", job: "Actor", characterName: "Ian Donnelly", department: "Acting" } }
        ].map(credit => facts.credit(credit));
    }

    function sampleSeries(withoutNext) {
        return {
            publicId: "series-severance",
            name: "Severance",
            overview: "Work-life balance, severed.",
            posterUrl: "image://sized/poster",
            backdropUrl: "image://sized/backdrop",
            unseasonedCount: 0,
            seasons: [
                { publicId: "season-1", number: 1, name: "Season 1", ownedCount: 1, totalCount: 1, watchedCount: 0 },
                { publicId: "season-2", number: 2, name: "Season 2", ownedCount: 1, totalCount: 1, watchedCount: 0 },
                { publicId: "season-3", number: 3, name: "Season 3", ownedCount: 1, totalCount: 1, watchedCount: 0 }
            ]
        };
    }

    function sampleEpisodes() {
        return [
            {
                publicId: "episode-s1e1",
                name: "Good News",
                stillUrl: "",
                seasonNumber: 1,
                episodeNumber: 1,
                seasonPublicId: "season-1",
                defaultVideoPublicId: "video-s1e1",
                watched: true,
                progress: 1,
                videos: [{ publicId: "video-s1e1", duration: 3000, positionSeconds: 0 }]
            },
            {
                publicId: "episode-s2e5",
                name: "Troy",
                stillUrl: "",
                seasonNumber: 2,
                episodeNumber: 5,
                seasonPublicId: "season-2",
                defaultVideoPublicId: "video-s2e5",
                watched: false,
                progress: 0.4,
                videos: [{ publicId: "video-s2e5", duration: 2800, positionSeconds: 1200 }]
            },
            {
                publicId: "episode-s3e1",
                name: "Hello, Ms. Cobel",
                stillUrl: "",
                seasonNumber: 3,
                episodeNumber: 1,
                seasonPublicId: "season-3",
                defaultVideoPublicId: "video-s3e1",
                watched: false,
                progress: null,
                videos: [{ publicId: "video-s3e1", duration: 2900, positionSeconds: 0 }]
            }
        ].map(episode => facts.episode(episode));
    }

    function viewingItem(kind, id, extra) {
        const base = {
            titleKind: kind,
            titleId: id,
            videoId: "video-" + id,
            title: "Arrival",
            posterUrl: "",
            seriesTitle: null,
            seasonNumber: null,
            episodeNumber: null,
            positionSeconds: 0,
            lastPlayedAt: null,
            expiresAt: null
        };
        if (extra) {
            for (const key in extra) base[key] = extra[key];
        }
        return facts.viewingItem(base);
    }

    function sampleMovies(count) {
        const list = [];
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWX";
        for (let i = 0; i < count; ++i) {
            const title = letters.charAt(i % letters.length) + " Movie " + (i + 1);
            list.push(facts.movie({
                publicId: "movie-" + (i + 1),
                title: title,
                year: 2000 + i,
                genres: [{ slug: "drama", name: "Drama" }],
                videos: [{ publicId: "video-" + (i + 1), duration: 6000, positionSeconds: 0 }],
                defaultVideoPublicId: "video-" + (i + 1),
                watched: false,
                progress: null
            }));
        }
        return list;
    }

    function sampleSeriesList() {
        return [
            { publicId: "series-a", name: "Abbey", overview: "", seasons: [{ publicId: "s1", number: 1 }], unseasonedCount: 0 },
            { publicId: "series-m", name: "Mildred", overview: "", seasons: [{ publicId: "s1", number: 1 }], unseasonedCount: 0 },
            { publicId: "series-z", name: "Zebra", overview: "", seasons: [], unseasonedCount: 0 }
        ].map(series => facts.series(series));
    }

    Component {
        id: movieDetailComponent
        MovieDetailScreen {
            width: 1412
            height: 972
        }
    }

    Component {
        id: seriesDetailComponent
        SeriesDetailScreen {
            width: 1412
            height: 972
        }
    }

    Component {
        id: moviesHomeComponent
        MoviesHome {
            width: 1412
            height: 972
        }
    }

    Component {
        id: tvHomeComponent
        TvHome {
            width: 1412
            height: 972
        }
    }

    Component {
        id: movieGridComponent
        MovieGrid {
            width: 1412
            height: 972
        }
    }

    Component {
        id: genresComponent
        MovieGenres {
            width: 1412
            height: 972
        }
    }

    Component {
        id: seriesGridComponent
        SeriesGrid {
            width: 1412
            height: 972
        }
    }

    Component {
        id: stackHostComponent

        FocusScope {
            id: host
            width: 1412
            height: 972
            property alias stack: stack

            NavigationStack {
                id: stack
                anchors.fill: parent
            }
        }
    }

    /** An item's place on the page. */
    function boxOf(item, page) {
        const box = item.mapToItem(page, 0, 0, item.width, item.height);
        return { left: box.x, top: box.y, right: box.x + box.width, bottom: box.y + box.height };
    }

    function overlap(a, b) {
        return a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
    }

    function playsOf(screen) {
        const plays = [];
        screen.playRequested.connect((videoId, startSeconds) => plays.push(videoId + " " + startSeconds));
        return plays;
    }

    // The page of a film

    function test_a_begun_movie_resumes_first_and_starts_over_second() {
        const screen = create(movieDetailComponent, { movie: facts.movie(resumableMovie()), credits: sampleCredits() });
        const plays = playsOf(screen);
        screen.focusInitial();

        compare(screen.titleText.text, "Arrival");
        compare(screen.factsText.text, "2016 · 1h 56m · 7.6 rating · Science Fiction");
        compare(screen.actions.primaryButton.text, "Resume");
        compare(screen.actions.positionLabel.text, "Resume at 42:05");
        verify(screen.actions.primaryButton.activeFocus);
        verify(boxOf(screen.actions.primaryButton, screen).left < boxOf(screen.actions.startOverButton, screen).left);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        pressKey(Qt.Key_Right);
        verify(screen.actions.startOverButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(plays, ["video-arrival 2525", "video-arrival 0"]);
        pressKey(Qt.Key_Left);
        verify(screen.actions.primaryButton.activeFocus);
        compare(screen.castList.repeater.count, 2);
    }

    function test_a_movie_that_was_not_begun_has_play_alone() {
        const movie = resumableMovie();
        movie.videos[0].positionSeconds = 0;
        movie.progress = 0;
        const screen = create(movieDetailComponent, { movie: facts.movie(movie), credits: [] });
        const plays = playsOf(screen);
        screen.focusInitial();
        compare(screen.actions.primaryButton.text, "Play");
        verify(!screen.actions.startOverButton.visible && !screen.actions.positionLabel.visible);
        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Return);
        compare(plays, ["video-arrival 0"]);
    }

    function test_a_movie_that_cannot_play_says_why() {
        const movie = resumableMovie();
        movie.videos[0].source = { kind: "disc", format: "bluray", playable: false, unavailableReason: "disc_title_requires_encoding" };
        const screen = create(movieDetailComponent, { movie: facts.movie(movie), credits: [] });
        screen.focusInitial();
        verify(!screen.actions.primaryButton.visible);
        compare(screen.actions.refusalLabel.text, "This disc needs a server that encodes video.");
        verify(screen.activeFocus, "Back is heard");
    }

    function test_every_part_of_a_movie_has_its_place_data() {
        const longTitle = "The Extraordinarily Long and Slightly Damp Expedition of Captain Abelone Mikkelsen-Quist to the Very Last Lighthouse";
        const longText = "A linguist learns an alien language. ".repeat(60);
        const films = [
            ["short", {}],
            ["long", { title: longTitle, overview: longText, genres: Array.from({ length: 9 }, (_, i) => ({ slug: "g" + i, name: "Science Fiction " + i })) }],
            ["poster missing", { posterUrl: null }],
            ["bare", { posterUrl: null, backdropUrl: null, overview: null, year: null, runtime: null, rating: null, genres: [] }],
            ["other scripts", { title: "ليلة طويلة على النهر", genres: [{ slug: "a", name: "דרמה" }] }]
        ];
        const rows = [];
        for (const [width, height] of testCase.pageSizes) {
            for (const [film, changes] of films) rows.push({ tag: width + "x" + height + ", " + film, width: width, height: height, changes: changes });
        }
        return rows;
    }

    function test_every_part_of_a_movie_has_its_place(data) {
        const screen = create(movieDetailComponent, {
            width: data.width, height: data.height, credits: sampleCredits().concat(sampleCredits(), sampleCredits(), sampleCredits()),
            movie: facts.movie(Object.assign(resumableMovie(), data.changes))
        });
        screen.focusInitial();
        waitForRendering(screen);

        const parts = [screen.picture, screen.titleText, screen.factsText, screen.overviewLabel, screen.actions, screen.castList].filter(item => item.visible);
        verify(parts.includes(screen.picture) && parts.includes(screen.titleText) && parts.includes(screen.actions));
        for (const part of parts) {
            const box = boxOf(part, screen);
            verify(box.left >= Theme.space.md && box.right <= screen.width - Theme.space.md + 1, part + " is beside the page");
            verify(box.top >= 0 && box.bottom <= screen.height, part + " ends at " + box.bottom);
        }
        for (let i = 0; i < parts.length; ++i) {
            for (let j = i + 1; j < parts.length; ++j) verify(!overlap(boxOf(parts[i], screen), boxOf(parts[j], screen)), parts[i] + " over " + parts[j]);
        }
        verify(screen.castList.repeater.count >= 2, "some of the cast");
        verify(screen.actions.primaryButton.activeFocus);
        compare(screen.titleText.effectiveHorizontalAlignment, Text.AlignLeft);
        compare(boxOf(screen.picture, screen).left, Theme.space.md);
        compare(boxOf(screen.picture, screen).top, 0);
    }

    function test_the_picture_is_the_poster_or_the_backdrop_or_the_initial() {
        const screen = create(movieDetailComponent, { movie: facts.movie(resumableMovie()) });
        tryCompare(screen.picture.image, "status", Image.Ready);
        fuzzyCompare(screen.picture.width / screen.picture.height, 2 / 3, 0.01);
        screen.movie = facts.movie(Object.assign(resumableMovie(), { posterUrl: null }));
        compare(screen.picture.source, "image://sized/backdrop");
        fuzzyCompare(screen.picture.width / screen.picture.height, 16 / 9, 0.01);
        screen.movie = facts.movie(Object.assign(resumableMovie(), { posterUrl: null, backdropUrl: null }));
        verify(screen.picture.standInText.visible);
        compare(screen.picture.standInText.text, "A");
        fuzzyCompare(screen.picture.width / screen.picture.height, 2 / 3, 0.01);
    }

    function test_a_page_waits_with_the_focus_for_its_movie() {
        const screen = create(movieDetailComponent, { movie: ({}), loading: true });
        screen.focusInitial();
        compare(screen.stateView.state, "loading");
        screen.loading = false;
        screen.movie = facts.movie(resumableMovie());
        tryVerify(() => screen.actions.primaryButton.activeFocus);
        screen.loading = true;
        verify(!screen.showsState, "what is there stays while it is read again");
    }

    function test_a_movie_that_cannot_be_read_says_why() {
        const screen = create(movieDetailComponent, { movie: ({}), errorMessage: "There is no such movie." });
        screen.focusInitial();
        compare(screen.stateView.messageText.text, "There is no such movie.");
        verify(screen.stateView.retryButton.activeFocus);
        screen.serverUnreachable = true;
        compare(screen.stateView.state, "serverUnreachable");
    }

    // The page of a series

    function seriesScreen(goOn, properties) {
        const episodes = sampleEpisodes();
        return create(seriesDetailComponent, Object.assign({
            series: facts.series(sampleSeries(), episodes, goOn ? [goOn] : []), episodes: episodes, credits: sampleCredits()
        }, properties || {}));
    }

    function begunEpisode() {
        return viewingItem("episode", "episode-s2e5", { title: "Troy", seriesTitle: "Severance", seasonNumber: 2, episodeNumber: 5, positionSeconds: 1200 });
    }

    function test_a_series_opens_at_the_episode_to_go_on_with() {
        const screen = seriesScreen(begunEpisode());
        const plays = playsOf(screen);
        screen.focusInitial();
        compare(screen.titleText.text, "Severance");
        compare(screen.openTab, "season-2");
        compare(screen.visibleEpisodes.map(episode => episode.publicId), ["episode-s2e5"]);
        compare(screen.actions.primaryButton.text, "Resume S02 E05");
        compare(screen.actions.positionLabel.text, "Resume at 20:00");
        verify(screen.actions.primaryButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Return);
        screen.actions.startOverButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(plays, ["video-s2e5 1200", "video-s2e5 0"]);

        screen.chooseTab("season-1");
        compare(screen.actions.primaryButton.text, "Resume S02 E05", "the button is the series', whichever season is open");
    }

    function test_the_arrows_lead_from_play_to_the_episodes_and_the_seasons() {
        const screen = seriesScreen(begunEpisode());
        const plays = playsOf(screen);
        screen.focusInitial();
        pressKey(Qt.Key_Right);
        verify(screen.episodeList.rowAt(0).activeFocus);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Return);
        compare(plays, ["video-s2e5 1200"]);
        pressKey(Qt.Key_Up);
        verify(screen.tabRow.repeater.itemAt(1).activeFocus);
        pressKey(Qt.Key_Left);
        compare(screen.openTab, "season-1");
        compare(screen.visibleEpisodes.map(episode => episode.publicId), ["episode-s1e1"]);
        pressKey(Qt.Key_Left);
        verify(screen.actions.primaryButton.activeFocus, "left of the first season stands Play");
        pressKey(Qt.Key_Right);
        verify(screen.episodeList.rowAt(0).activeFocus);
        pressKey(Qt.Key_Left);
        verify(screen.actions.primaryButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
    }

    function test_the_last_tab_has_the_whole_text_and_the_cast() {
        const text = "Work-life balance, severed. ".repeat(20).trim();
        const episodes = sampleEpisodes();
        const screen = seriesScreen(null, { series: facts.series(Object.assign(sampleSeries(), { overview: text }), episodes) });
        waitForRendering(screen);
        compare(screen.tabs.map(tab => tab.label), ["Season 1", "Season 2", "Season 3", "About"]);
        screen.focusTabs();
        for (let i = 0; i < 3; ++i) pressKey(Qt.Key_Right);
        compare(screen.openTab, "about");
        verify(screen.tabRow.repeater.itemAt(3).activeFocus);
        verify(screen.aboutText.visible && !screen.episodeList.visible);
        const whole = findChild(screen, "seriesWholeOverview");
        compare(whole.text, text);
        verify(!whole.truncated);
        compare(screen.castList.repeater.count, 2);
        pressKey(Qt.Key_Down);
        verify(screen.tabRow.repeater.itemAt(3).activeFocus, "there is nothing to press below");
        screen.series = facts.series(Object.assign(sampleSeries(), { overview: text }), episodes);
        compare(screen.openTab, "about", "also when the series is read again");
    }

    function test_a_series_of_one_season_without_a_text_needs_no_tabs() {
        const episodes = [facts.episode({ publicId: "e", name: null, seasonNumber: 1, episodeNumber: 1, seasonPublicId: "one", defaultVideoPublicId: "v", videos: [{ publicId: "v", duration: 95 }] })];
        const screen = create(seriesDetailComponent, {
            series: facts.series({ publicId: "s", name: "Home videos", seasons: [{ publicId: "one", number: 1, ownedCount: 1 }] }, episodes), episodes: episodes
        });
        screen.focusInitial();
        verify(!screen.tabRow.visible);
        compare(screen.actions.primaryButton.text, "Play S01 E01");
        pressKey(Qt.Key_Right);
        const row = screen.episodeList.rowAt(0);
        verify(row.activeFocus);
        compare(row.line, "", "its number is its name already");
        compare(row.still.standInText.text, "1");
        pressKey(Qt.Key_Up);
        verify(row.activeFocus);
    }

    function test_a_series_without_episodes_can_be_asked_again() {
        const screen = create(seriesDetailComponent, { series: facts.series({ publicId: "s", name: "Home videos", seasons: [] }, []), episodes: [] });
        let asked = 0;
        screen.refreshRequested.connect(() => ++asked);
        screen.focusInitial();
        waitForRendering(screen);
        verify(screen.emptyState.visible && screen.emptyState.retryButton.activeFocus);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Return);
        compare(asked, 1);
        const episodes = [facts.episode({ publicId: "e", name: "One", seasonNumber: 1, episodeNumber: 1, seasonPublicId: "one", defaultVideoPublicId: "v", videos: [{ publicId: "v", duration: 95 }] })];
        screen.episodes = episodes;
        screen.series = facts.series({ publicId: "s", name: "Home videos", seasons: [{ publicId: "one", number: 1, ownedCount: 1 }] }, episodes);
        tryVerify(() => screen.actions.primaryButton.activeFocus);
        verify(!screen.emptyState.visible);
        compare(visibleFocusRings(screen), 1);

        // They can go again while one of them has the focus.
        pressKey(Qt.Key_Right);
        verify(screen.episodeList.rowAt(0).activeFocus);
        screen.series = facts.series({ publicId: "s", name: "Home videos", seasons: [] }, []);
        screen.episodes = [];
        tryVerify(() => screen.emptyState.retryButton.activeFocus);
        compare(visibleFocusRings(screen), 1);
    }

    function test_a_series_without_a_next_episode_opens_on_the_first_numbered_season() {
        const episodes = [
            { publicId: "ep3", name: "Three", seasonNumber: 3, episodeNumber: 1, seasonPublicId: "season-3", videos: [] },
            { publicId: "ep1", name: "One", seasonNumber: 1, episodeNumber: 1, seasonPublicId: "season-1", videos: [] }
        ].map(episode => facts.episode(episode));
        const screen = create(seriesDetailComponent, {
            series: facts.series({ publicId: "s", name: "Out of Order", seasons: [
                { publicId: "season-3", number: 3, name: "Season 3", ownedCount: 1 }, { publicId: "season-1", number: 1, name: "Season 1", ownedCount: 1 }
            ] }, episodes), episodes: episodes
        });
        compare(screen.openTab, "season-1");
        screen.focusInitial();
        verify(screen.episodeList.rowAt(0).activeFocus, "without a video there is no Play");
    }

    function test_a_series_keeps_the_chosen_season_when_its_rows_come_again() {
        const episodes = sampleEpisodes();
        const read = () => facts.series(sampleSeries(), episodes);
        const screen = create(seriesDetailComponent, { series: read(), episodes: episodes });
        compare(screen.openTab, "season-1");
        screen.chooseTab("season-3");
        screen.series = read();
        compare(screen.openTab, "season-3");
        screen.series = {};
        screen.series = read();
        compare(screen.openTab, "season-3");

        screen.chooseTab("season-1");
        const next = { titleKind: "episode", titleId: "episode-s3e1", videoId: "video-s3e1", title: "", seasonNumber: 3, episodeNumber: 1 };
        screen.series = facts.series(Object.assign(sampleSeries(), { publicId: "series-other" }), episodes, [next]);
        compare(screen.openTab, "season-3", "the season of the other series' next episode");
    }

    function test_an_episode_shows_its_state_its_progress_and_its_length() {
        const episodes = [
            { publicId: "seen", name: "Good News", seasonNumber: 1, episodeNumber: 1, watched: true, progress: 1, videos: [{ publicId: "a", duration: 3060 }] },
            { publicId: "begun", name: "Half Loop", seasonNumber: 1, episodeNumber: 2, progress: 0.4, videos: [{ publicId: "b", duration: 3900, positionSeconds: 1560 }] },
            { publicId: "new", name: "In Perpetuity", seasonNumber: 1, episodeNumber: 3, airDate: "2022-02-25", videos: [{ publicId: "c" }] }
        ].map(episode => facts.episode(Object.assign(episode, { seasonPublicId: "season-1" })));
        const screen = create(seriesDetailComponent, { series: facts.series(sampleSeries(), episodes), episodes: episodes });
        waitForRendering(screen);
        const rows = [0, 1, 2].map(i => screen.episodeList.rowAt(i));
        compare(rows.map(row => row.line), ["Episode 1 · Watched", "Episode 2 · Resume at 26:00", "Episode 3 · 2022-02-25"]);
        compare(rows.map(row => row.progressBar.visible), [false, true, false]);
        compare(rows.map(row => row.Accessible.name), ["Good News, Episode 1 · Watched, 51:00", "Half Loop, Episode 2 · Resume at 26:00, 1:05:00", "In Perpetuity, Episode 3 · 2022-02-25"]);
    }

    function longSeason(count) {
        return Array.from({ length: count }, (_, i) => facts.episode({
            publicId: "episode-" + i, name: "Episode " + i, stillUrl: "image://sized/still-" + i, seasonNumber: 1, episodeNumber: i + 1,
            seasonPublicId: "season-1", defaultVideoPublicId: "v" + i, videos: [{ publicId: "v" + i }]
        }));
    }

    function test_a_long_season_opens_at_the_next_episode_and_loads_the_stills_near_it() {
        const episodes = longSeason(120);
        const next = viewingItem("episode", "episode-80", { seasonNumber: 1, episodeNumber: 81 });
        const screen = create(seriesDetailComponent, { series: facts.series(sampleSeries(), episodes, [next]), episodes: episodes });
        screen.focusInitial();
        waitForRendering(screen);
        const list = screen.episodeList;
        tryVerify(() => list.rowAt(80) !== null);
        compare(list.rowAt(0), null);
        verify(episodes.filter((_, i) => list.rowAt(i) !== null).length <= 18);
        pressKey(Qt.Key_Right);
        const row = list.rowAt(80);
        verify(row.activeFocus);
        const ring = boxOf(row.focusRing, list);
        verify(ring.left >= 0 && ring.top >= 0 && ring.right <= list.width && ring.bottom <= list.height, "nothing cuts the row");
    }

    function test_a_season_that_fits_begins_with_its_first_episode() {
        const episodes = longSeason(12);
        const next = viewingItem("episode", "episode-3", { seasonNumber: 1, episodeNumber: 4 });
        const screen = create(seriesDetailComponent, { series: facts.series(sampleSeries(), episodes, [next]), episodes: episodes });
        waitForRendering(screen);
        wait(20);
        verify(boxOf(screen.episodeList.rowAt(0), screen.episodeList).top >= 0);
        screen.focusInitial();
        pressKey(Qt.Key_Right);
        verify(screen.episodeList.rowAt(3).activeFocus);
    }

    function test_many_seasons_scroll_with_the_focus() {
        const seasons = Array.from({ length: 24 }, (_, i) => ({ publicId: "s" + i, number: i + 1, ownedCount: 1 }));
        const screen = create(seriesDetailComponent, { series: facts.series(Object.assign(sampleSeries(), { seasons: seasons })), episodes: [] });
        waitForRendering(screen);
        screen.focusTabs();
        for (let i = 0; i < 23; ++i) pressKey(Qt.Key_Right);
        compare(screen.openTab, "s23");
        wait(200);
        const tab = boxOf(screen.tabRow.repeater.itemAt(23), screen);
        verify(tab.left >= boxOf(screen.tabRow, screen).left && tab.right <= boxOf(screen.tabRow, screen).right, "the open tab is seen");
    }

    function test_every_part_of_a_series_has_its_place_data() {
        const rows = [];
        for (const [width, height] of testCase.pageSizes) {
            const page = { width: width, height: height }, tag = width + "x" + height;
            rows.push({ tag: tag + ", all", page: page, changes: {} });
            rows.push({ tag: tag + ", long", page: page, changes: { name: "The Extraordinarily Long Expedition of Captain Abelone Mikkelsen-Quist", overview: "Work-life balance, severed. ".repeat(60) } });
            rows.push({ tag: tag + ", bare", page: page, changes: { posterUrl: null, backdropUrl: null, overview: "" } });
        }
        return rows;
    }

    function test_every_part_of_a_series_has_its_place(data) {
        const episodes = sampleEpisodes();
        const screen = seriesScreen(null, Object.assign({ series: facts.series(Object.assign(sampleSeries(), data.changes), episodes, [begunEpisode()]) }, data.page));
        screen.focusInitial();
        waitForRendering(screen);
        const overview = findChild(screen, "seriesOverview");
        const parts = [screen.picture, screen.titleText, screen.actions, overview, screen.tabRow, screen.episodeList.rowAt(0)].filter(item => item.visible);
        for (const part of parts) {
            const box = boxOf(part, screen);
            verify(box.left >= Theme.space.md && box.right <= screen.width - Theme.space.md + 1, part + " is beside the page");
            verify(box.top >= 0 && box.bottom <= screen.height, part + " ends at " + box.bottom);
        }
        for (let i = 0; i < parts.length; ++i) {
            for (let j = i + 1; j < parts.length; ++j) verify(!overlap(boxOf(parts[i], screen), boxOf(parts[j], screen)), parts[i] + " over " + parts[j]);
        }
        for (const button of [screen.actions.primaryButton, screen.actions.startOverButton]) verify(boxOf(button, screen).right <= boxOf(screen.tabRow, screen).left);
    }

    // The start pages and the grids

    function startRow(id, kind, items) {
        return { id: id, title: id, kind: kind, items: items };
    }

    function test_a_library_where_nothing_was_begun_shows_its_titles() {
        const home = create(moviesHomeComponent, { titleRows: [startRow("added", "movie", sampleMovies(5))] });
        const opened = [];
        home.titleActivated.connect((kind, id) => opened.push(kind + " " + id));
        home.focusInitial();
        verify(!home.showsState);
        compare(home.titleText.text, "Movies");
        compare(home.ways.map(way => way.label), ["All movies", "Genres", "Favorites"]);
        const tile = home.rowAt(0).tileAt(0);
        verify(tile.activeFocus);
        compare(tile.title, "A Movie 1");
        compare(tile.subtitle, "2000");
        compare(activeFocusLeaves(home), 1);
        compare(visibleFocusRings(home), 1);
        pressKey(Qt.Key_Return);
        compare(opened, ["movie movie-1"]);

        const empty = create(moviesHomeComponent, { titleRows: [] });
        empty.focusInitial();
        compare(empty.stateView.headingText.text, "There are no movies yet");
        verify(empty.stateView.messageText.text.includes("Ask the person who runs it"));
        verify(empty.stateView.retryButton.activeFocus);
    }

    function test_the_start_page_of_the_series_has_what_to_go_on_with_above_the_shows() {
        const troy = Object.assign(begunEpisode(), { posterUrl: "image://sized/still" });
        const tv = create(tvHomeComponent, { titleRows: [startRow("begun", "begun", [troy]), startRow("series", "series", sampleSeriesList())] });
        const begun = [], opened = [];
        tv.begunActivated.connect(item => begun.push(item.videoId));
        tv.titleActivated.connect((kind, id) => opened.push(kind + " " + id));
        waitForRendering(tv);
        tv.focusInitial();
        const tile = tv.rowAt(0).tileAt(0);
        compare([tile.kind, tile.title, tile.subtitle, tile.detail], ["wide", "Severance", "S02 E05 · Troy", "Resume at 20:00"]);
        tryCompare(tile.artwork.image, "status", Image.Ready);
        pressKey(Qt.Key_Return);
        compare(begun, ["video-episode-s2e5"]);
        pressKey(Qt.Key_Down);
        verify(tv.rowAt(1).activeFocus);
        compare(tv.rowAt(1).tileAt(0).subtitle, "1 season");
        tv.rowAt(1).focusItem(1);
        pressKey(Qt.Key_Return);
        compare(opened, ["series series-m"]);
    }

    function test_a_begun_movie_shows_its_backdrop_or_the_upper_part_of_its_poster() {
        const begun = Object.assign(viewingItem("movie", "arrival", { positionSeconds: 2525, posterUrl: "image://sized/poster" }), { backdropUrl: "image://sized/backdrop", progress: 0.4 });
        const plain = viewingItem("movie", "arrival", { positionSeconds: 2525, posterUrl: "image://sized/poster" });
        const still = viewingItem("episode", "e", { posterUrl: "image://sized/still" });
        const home = create(moviesHomeComponent, { titleRows: [startRow("begun", "begun", [begun, plain, still])] });
        const [first, second, third] = home.rows[0].items;
        compare([first.artworkUrl, first.cropY, first.progress], ["image://sized/backdrop", 0.5, 0.4]);
        compare([first.title, first.subtitle, first.detail], ["Arrival", "Resume at 42:05", ""]);
        compare([second.artworkUrl, second.cropY, second.progress], ["image://sized/poster", 0.22, 0]);
        compare([third.artworkUrl, third.cropY], ["image://sized/still", 0.5]);
    }

    function test_the_way_back_from_a_movie_leads_to_its_poster() {
        const host = create(stackHostComponent);
        const stack = host.stack;
        const grid = stack.push(movieGridComponent, { titles: sampleMovies(24) });
        wait(0);
        verify(grid.grid.tileAt(0).activeFocus);
        compare(grid.grid.title, "All movies");

        for (let i = 0; i < 4; ++i) pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        const savedIndex = grid.grid.currentIndex, savedY = grid.grid.flickable.contentY;
        verify(savedIndex > 0 && savedY > 0);
        const savedFocus = host.Window.activeFocusItem;
        grid.activated.connect(movie => stack.push(movieDetailComponent, { movie: movie }));
        pressKey(Qt.Key_Return);
        compare(stack.depth, 2);
        verify(stack.currentScreen.actions.primaryButton.activeFocus);
        compare(activeFocusLeaves(host), 1);

        pressKey(Qt.Key_Escape);
        compare(stack.depth, 1);
        verify(savedFocus.activeFocus);
        compare(grid.grid.currentIndex, savedIndex);
        compare(grid.grid.flickable.contentY, savedY);
        compare(visibleFocusRings(host), 1);
    }

    function test_the_way_back_leads_to_the_same_episode() {
        const host = create(stackHostComponent);
        const episodes = longSeason(40);
        const screen = host.stack.push(seriesDetailComponent, { series: facts.series(sampleSeries(), episodes), episodes: episodes });
        waitForRendering(screen);
        screen.focusEpisode(30);
        const contentY = screen.episodeList.flickable.contentY;
        host.stack.push(movieDetailComponent, { movie: facts.movie(resumableMovie()) });
        pressKey(Qt.Key_Escape);
        verify(screen.episodeList.rowAt(30).activeFocus);
        compare(screen.episodeList.flickable.contentY, contentY);
    }

    function test_a_letter_leads_to_the_series_that_begin_with_it() {
        const grid = create(seriesGridComponent, { titles: sampleSeriesList() });
        const activated = [];
        grid.activated.connect(item => activated.push(item.publicId));
        grid.focusInitial();
        compare(grid.letterStrip.letters, ["A", "M", "Z"]);
        pressKey(Qt.Key_Left);
        verify(grid.letterStrip.repeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Down);
        compare(visibleFocusRings(grid), 1);
        pressKey(Qt.Key_Return);
        verify(grid.grid.tileAt(1).activeFocus);
        compare(grid.grid.tileAt(1).title, "Mildred");
        pressKey(Qt.Key_Return);
        compare(activated, ["series-m"]);
    }

    function test_a_grid_says_why_it_is_empty_and_gives_its_first_title_the_focus() {
        const grid = create(movieGridComponent, { loading: true });
        grid.focusInitial();
        compare(grid.stateView.state, "loading");
        grid.titles = sampleMovies(3);
        grid.loading = false;
        tryVerify(() => grid.grid.tileAt(0)?.activeFocus);
        grid.titles = [];
        tryCompare(grid.stateView.headingText, "text", "There are no movies yet");
        tryVerify(() => grid.stateView.retryButton.activeFocus);
        grid.errorMessage = "Children do not see this.";
        compare(grid.stateView.messageText.text, "Children do not see this.");
    }

    function test_the_genres_lead_to_their_movies() {
        const genres = Array.from({ length: 30 }, (_, i) => ({ slug: "g" + i, name: "Genre " + i, countText: i + 1 + " movies" }));
        const page = create(genresComponent, { genres: genres });
        const opened = [];
        page.activated.connect(genre => opened.push(genre.slug));
        waitForRendering(page);
        page.focusInitial();
        for (let i = 0; i < 20; ++i) pressKey(Qt.Key_Down);
        verify(page.list.rowAt(20).activeFocus);
        pressKey(Qt.Key_Return);
        compare(opened, ["g20"]);
        const state = page.saveState();
        const later = create(genresComponent, { genres: genres });
        waitForRendering(later);
        later.restoreState(state);
        verify(later.list.rowAt(20).activeFocus);

        const empty = create(genresComponent, {});
        empty.focusInitial();
        compare(empty.stateView.headingText.text, "There are no genres yet");
        verify(empty.stateView.retryButton.activeFocus);
    }

    function test_every_page_begins_at_the_same_place() {
        const film = create(movieDetailComponent, { movie: facts.movie(resumableMovie()) });
        const show = seriesScreen(null);
        const home = create(moviesHomeComponent, { titleRows: [startRow("added", "movie", sampleMovies(5))] });
        for (const [page, first] of [[film, film.picture], [show, show.picture], [home, home.titleText], [home, home.rowAt(0).tileAt(0)]]) {
            compare(boxOf(first, page).left, Theme.space.md);
        }
    }

    function test_the_focused_poster_of_a_grid_is_whole_data() {
        return [{ tag: "4:3", width: 932 }, { tag: "16:9", width: 1412 }, { tag: "21:9", width: 2052 }];
    }

    function test_the_focused_poster_of_a_grid_is_whole(data) {
        const page = create(movieGridComponent, { width: data.width, titles: sampleMovies(60) });
        waitForRendering(page);
        const grid = page.grid;
        for (const index of [0, grid.effectiveColumns, 59]) {
            grid.focusIndex(index);
            wait(200);
            const tile = grid.tileAt(index);
            verify(tile.activeFocus);
            const ring = boxOf(tile.focusRing, grid.viewport);
            verify(ring.top >= 0 && ring.bottom <= grid.viewport.height, [ring.top, ring.bottom] + " in " + grid.viewport.height);
        }
    }
}
