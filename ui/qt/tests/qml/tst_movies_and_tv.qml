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
    width: 1728
    height: 972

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
            width: 1600
            height: 972
        }
    }

    Component {
        id: seriesDetailComponent
        SeriesDetailScreen {
            width: 1600
            height: 972
        }
    }

    Component {
        id: moviesHomeComponent
        MoviesHome {
            width: 1600
            height: 972
        }
    }

    Component {
        id: tvHomeComponent
        TvHome {
            width: 1600
            height: 972
        }
    }

    Component {
        id: movieGridComponent
        MovieGrid {
            width: 1600
            height: 972
        }
    }

    Component {
        id: seriesGridComponent
        SeriesGrid {
            width: 1600
            height: 972
        }
    }

    Component {
        id: stackHostComponent

        FocusScope {
            id: host
            width: 1600
            height: 972
            property alias stack: stack

            NavigationStack {
                id: stack
                anchors.fill: parent
            }
        }
    }

    function test_resumable_movie_shows_resume_position_and_start_over() {
        const screen = create(movieDetailComponent, {
            movie: facts.movie(resumableMovie()),
            credits: sampleCredits()
        });
        verify(screen !== null);
        screen.focusInitial();
        wait(0);

        verify(screen.hasMovie);
        compare(screen.titleText, "Arrival");
        compare(screen.metadataText, "2016 · 116 min · 7.6 rating");
        verify(screen.resumable);
        compare(screen.resumeSeconds, 2525);
        compare(screen.header.primaryActionText, "Resume");
        compare(screen.header.secondaryActionText, "Start over");
        verify(screen.header.secondaryButton.visible);
        verify(screen.resumePositionLabel.visible);
        verify(screen.resumePositionLabel.text.indexOf("42:05") >= 0);
        compare(screen.castList.repeater.count, 2);
        verify(screen.posterImage.visible);
        verify(screen.backdropImage.visible);

        verify(screen.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        const plays = [];
        const startOvers = [];
        screen.playRequested.connect(function(videoId, startSeconds) {
            plays.push({ videoId: videoId, startSeconds: startSeconds });
        });
        screen.startOverRequested.connect(function(videoId) {
            startOvers.push(videoId);
        });

        pressKey(Qt.Key_Return);
        compare(plays.length, 1);
        compare(plays[0].videoId, "video-arrival");
        compare(plays[0].startSeconds, 2525);
        compare(startOvers.length, 0);

        screen.header.secondaryButton.forceActiveFocus();
        wait(0);
        compare(visibleFocusRings(screen), 1);
        pressKey(Qt.Key_Return);
        compare(plays.length, 2);
        compare(plays[1].videoId, "video-arrival");
        compare(plays[1].startSeconds, 0);
        compare(startOvers.length, 1);
        compare(startOvers[0], "video-arrival");
        compare(activeFocusLeaves(screen), 1);
    }

    function test_unresumed_movie_offers_play_without_start_over() {
        const movie = resumableMovie();
        movie.videos[0].positionSeconds = 0;
        movie.progress = 0;
        const screen = create(movieDetailComponent, { movie: facts.movie(movie), credits: [] });
        verify(screen !== null);
        screen.focusInitial();
        wait(0);

        verify(!screen.resumable);
        compare(screen.header.primaryActionText, "Play");
        verify(!screen.header.secondaryButton.visible);
        verify(!screen.resumePositionLabel.visible);
        const plays = [];
        screen.playRequested.connect(function(videoId, startSeconds) {
            plays.push({ videoId: videoId, startSeconds: startSeconds });
        });
        pressKey(Qt.Key_Return);
        compare(plays.length, 1);
        compare(plays[0].videoId, "video-arrival");
        compare(plays[0].startSeconds, 0);
    }

    function test_series_detail_opens_on_season_of_next_episode() {
        const next = viewingItem("episode", "episode-s2e5", {
            title: "Troy",
            seriesTitle: "Severance",
            seasonNumber: 2,
            episodeNumber: 5,
            positionSeconds: 0
        });
        const screen = create(seriesDetailComponent, {
            series: facts.series(sampleSeries(false), sampleEpisodes(), [next]),
            episodes: sampleEpisodes(),
            credits: sampleCredits()
        });
        verify(screen !== null);
        screen.focusInitial();
        wait(0);

        compare(screen.titleText, "Severance");
        compare(screen.selectedSeasonId, "season-2");
        compare(screen.selectedSeason.number, 2);
        compare(screen.seasonRepeater.count, 3);
        compare(screen.visibleEpisodes.length, 1);
        compare(screen.visibleEpisodes[0].publicId, "episode-s2e5");
        compare(screen.episodeList.count, 1);
        compare(screen.seasonRepeater.itemAt(1).variant, "primary");
        compare(screen.castList.repeater.count, 2);
        verify(screen.posterImage.visible);
        verify(screen.backdropImage.visible);
        verify(screen.headerResumable);
        compare(screen.header.primaryActionText, "Resume");
        verify(screen.header.secondaryButton.visible);
        verify(screen.headerResumeLabel.text.indexOf("20:00") >= 0);
        verify(screen.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        const plays = [];
        const episodesActivated = [];
        let seasonChanges = 0;
        screen.playRequested.connect(function(videoId, startSeconds) {
            plays.push({ videoId: videoId, startSeconds: startSeconds });
        });
        screen.episodeActivated.connect(function(episode, videoId, startSeconds) {
            episodesActivated.push({ id: episode.publicId, videoId: videoId, startSeconds: startSeconds });
        });
        screen.seasonSelected.connect(function(id) { seasonChanges += 1; });

        pressKey(Qt.Key_Return);
        compare(plays.length, 1);
        compare(plays[0].videoId, "video-s2e5");
        compare(plays[0].startSeconds, 1200);
        compare(episodesActivated[0].id, "episode-s2e5");

        pressKey(Qt.Key_Down);
        verify(screen.seasonRepeater.itemAt(1).activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Down);
        verify(screen.episodeList.rowAt(0).activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Return);
        compare(plays.length, 2);
        compare(plays[1].videoId, "video-s2e5");
        compare(plays[1].startSeconds, 1200);
        compare(episodesActivated.length, 2);

        screen.focusSeason(0);
        wait(0);
        verify(screen.seasonRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Return);
        compare(screen.selectedSeasonId, "season-1");
        compare(seasonChanges, 1);
        compare(screen.visibleEpisodes.length, 1);
        compare(screen.visibleEpisodes[0].publicId, "episode-s1e1");
        compare(screen.episodeList.count, 1);
        compare(screen.header.primaryActionText, "Play");
        verify(!screen.header.secondaryButton.visible);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);
    }

    function test_series_detail_without_next_episode_opens_on_first_numbered_season() {
        const series = {
            publicId: "series-out-of-order",
            name: "Out of Order",
            overview: "",
            unseasonedCount: 0,
            seasons: [
                { publicId: "season-3", number: 3, name: "Season 3", ownedCount: 1 },
                { publicId: "season-1", number: 1, name: "Season 1", ownedCount: 1 }
            ]
        };
        const episodes = [
            { publicId: "ep3", name: "Three", seasonNumber: 3, episodeNumber: 1, seasonPublicId: "season-3", videos: [] },
            { publicId: "ep1", name: "One", seasonNumber: 1, episodeNumber: 1, seasonPublicId: "season-1", videos: [] }
        ].map(episode => facts.episode(episode));
        const screen = create(seriesDetailComponent, {
            series: facts.series(series, episodes),
            episodes: episodes
        });
        verify(screen !== null);
        wait(0);
        compare(screen.selectedSeasonId, "season-1");
        compare(screen.visibleEpisodes.length, 1);
        compare(screen.visibleEpisodes[0].publicId, "ep1");
    }

    function test_series_detail_keeps_the_chosen_season_when_its_rows_come_again() {
        const episodes = sampleEpisodes();
        const read = () => facts.series(sampleSeries(true), episodes);
        const screen = create(seriesDetailComponent, { series: read(), episodes: episodes });
        compare(screen.selectedSeasonId, "season-1");
        screen.selectSeason("season-3");
        screen.series = read();
        compare(screen.selectedSeasonId, "season-3");
        screen.series = {};
        screen.series = read();
        compare(screen.selectedSeasonId, "season-3");
        compare(screen.visibleEpisodes[0].publicId, "episode-s3e1");

        const next = { titleKind: "episode", titleId: "episode-s3e1", videoId: "video-s3e1", title: "", seasonNumber: 3, episodeNumber: 1 };
        screen.selectSeason("season-1");
        screen.series = facts.series(Object.assign(sampleSeries(true), { publicId: "series-other" }), episodes, [next]);
        compare(screen.selectedSeasonId, "season-3", "the season of the other series' next episode");
        compare(screen.seasons[screen.currentSeasonIndex].key, "season-3");
    }

    function test_season_tabs_and_rows_read_as_on_the_desktop() {
        const episodes = [
            { publicId: "ep", name: "Troy", seasonNumber: 2, episodeNumber: 5, seasonPublicId: "season-2", videos: [], watched: true },
            { publicId: "special", name: null, seasonNumber: 0, episodeNumber: 1, seasonPublicId: "season-0", videos: [], airDate: "2022-02-18" }
        ].map(episode => facts.episode(episode));
        const screen = create(seriesDetailComponent, {
            series: facts.series({
                publicId: "series", name: "Severance", unseasonedCount: 1,
                seasons: [{ publicId: "season-0", number: 0, name: "Season 0" }, { publicId: "season-2", number: 2, name: null }]
            }, episodes),
            episodes: episodes
        });
        compare(screen.seasons.map(season => season.label).join(), "Season 2,Unseasoned,Specials");
        compare(screen.selectedSeasonId, "season-2");
        compare(screen.visibleEpisodes[0].label, "S02 E05");
        compare(screen.visibleEpisodes[0].stateText, "Watched");
        screen.selectSeason("season-0");
        compare(screen.visibleEpisodes[0].displayName, "Episode 1");
        compare(screen.visibleEpisodes[0].stateText, "2022-02-18");
    }

    function test_empty_continue_watching_and_up_next_rows_are_hidden() {
        const upNext = viewingItem("episode", "episode-s2e5", {
            title: "Troy",
            seriesTitle: "Severance",
            seasonNumber: 2,
            episodeNumber: 5
        });
        const tv = create(tvHomeComponent, {
            continueWatching: [],
            upNext: [upNext]
        });
        verify(tv !== null);
        tv.focusInitial();
        wait(0);

        verify(!tv.continueWatchingRow.visible);
        compare(tv.continueWatchingRow.count, 0);
        verify(tv.upNextRow.visible);
        compare(tv.upNextRow.count, 1);
        verify(!tv.showsState);
        verify(tv.upNextRow.tileAt(0).activeFocus);
        compare(activeFocusLeaves(tv), 1);
        compare(visibleFocusRings(tv), 1);

        const empty = create(moviesHomeComponent, {
            continueWatching: [],
            upNext: []
        });
        verify(empty !== null);
        empty.focusInitial();
        wait(0);
        verify(!empty.continueWatchingRow.visible);
        verify(!empty.upNextRow.visible);
        verify(empty.showsState);
        compare(empty.stateName, "emptyHome");
        verify(empty.stateView.visible);
        verify(empty.stateView.actionButton.activeFocus);
        let browseRequests = 0;
        empty.browseRequested.connect(function() { browseRequests += 1; });
        pressKey(Qt.Key_Return);
        compare(browseRequests, 1);
    }

    function test_home_leads_with_resume_rows_and_moves_between_rows() {
        const resumed = viewingItem("movie", "movie-arrival", {
            title: "Arrival",
            positionSeconds: 2525
        });
        const upNext = viewingItem("episode", "episode-s2e5", {
            title: "Troy",
            seriesTitle: "Severance",
            seasonNumber: 2,
            episodeNumber: 5
        });
        const home = create(moviesHomeComponent, {
            continueWatching: [resumed],
            upNext: [upNext]
        });
        verify(home !== null);
        home.focusInitial();
        wait(0);

        compare(home.titleText.text, "Movies");
        verify(home.continueWatchingRow.visible);
        verify(home.upNextRow.visible);
        compare(home.continueWatchingRow.title, "Continue Watching");
        compare(home.upNextRow.title, "Up Next");
        compare(home.continueWatchingRow.tileAt(0).title, "Arrival");
        compare(home.continueWatchingRow.tileAt(0).detail, "Resume at 42:05");
        tryVerify(() => home.upNextRow.tileAt(0) !== null);
        compare(home.upNextRow.tileAt(0).title, "Severance");
        compare(home.upNextRow.tileAt(0).subtitle, "S02 E05 · Troy");
        verify(home.continueWatchingRow.tileAt(0).activeFocus);
        compare(activeFocusLeaves(home), 1);
        compare(visibleFocusRings(home), 1);

        const resumedItems = [];
        const upNextItems = [];
        let browseRequests = 0;
        home.continueWatchingActivated.connect(function(index, item) {
            resumedItems.push({ index: index, item: item });
        });
        home.upNextActivated.connect(function(index, item) {
            upNextItems.push({ index: index, item: item });
        });
        home.browseRequested.connect(function() { browseRequests += 1; });

        pressKey(Qt.Key_Return);
        compare(resumedItems.length, 1);
        compare(resumedItems[0].index, 0);
        compare(resumedItems[0].item.titleId, "movie-arrival");

        pressKey(Qt.Key_Down);
        verify(home.upNextRow.tileAt(0).activeFocus);
        compare(activeFocusLeaves(home), 1);
        compare(visibleFocusRings(home), 1);
        pressKey(Qt.Key_Return);
        compare(upNextItems.length, 1);
        compare(upNextItems[0].item.titleId, "episode-s2e5");

        pressKey(Qt.Key_Down);
        verify(home.browseButton.activeFocus);
        compare(activeFocusLeaves(home), 1);
        compare(visibleFocusRings(home), 1);
        pressKey(Qt.Key_Return);
        compare(browseRequests, 1);

        pressKey(Qt.Key_Up);
        verify(home.upNextRow.tileAt(0).activeFocus);
        pressKey(Qt.Key_Up);
        verify(home.continueWatchingRow.tileAt(0).activeFocus);
    }

    function test_grid_activation_jump_and_back_restores_focus_and_scroll() {
        const host = create(stackHostComponent);
        verify(host !== null);
        const stack = host.stack;
        const grid = stack.push(movieGridComponent, { movies: sampleMovies(24) });
        verify(grid !== null);
        wait(0);
        compare(stack.depth, 1);
        verify(grid.grid.tileAt(0).activeFocus);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        for (let i = 0; i < 4; ++i) pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        wait(0);
        verify(grid.grid.currentIndex > 0);
        verify(grid.grid.flickable.contentY > 0);
        const savedIndex = grid.grid.currentIndex;
        const savedY = grid.grid.flickable.contentY;
        const savedFocus = host.Window.activeFocusItem;

        grid.movieActivated.connect(function(index, movie) {
            stack.push(movieDetailComponent, { movie: movie, credits: sampleCredits() });
        });
        pressKey(Qt.Key_Return);
        compare(stack.depth, 2);
        const detail = stack.currentScreen;
        verify(detail.titleText.length > 0);
        verify(detail.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        pressKey(Qt.Key_Escape);
        compare(stack.depth, 1);
        verify(host.Window.activeFocusItem === savedFocus);
        verify(savedFocus.activeFocus);
        compare(grid.grid.currentIndex, savedIndex);
        compare(grid.grid.flickable.contentY, savedY);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        stack.push(movieDetailComponent, { movie: facts.movie(resumableMovie()), credits: [] });
        wait(0);
        compare(stack.depth, 2);
        stack.currentScreen.backRequested.connect(function() { stack.pop(); });
        stack.currentScreen.header.backButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(stack.depth, 1);
        verify(savedFocus.activeFocus);
        compare(grid.grid.currentIndex, savedIndex);
        compare(activeFocusLeaves(host), 1);
    }

    function test_series_grid_letter_strip_jumps_to_matching_series() {
        const grid = create(seriesGridComponent, { series: sampleSeriesList() });
        verify(grid !== null);
        grid.focusInitial();
        wait(0);
        verify(grid.letterStrip.visible);
        compare(grid.grid.currentIndex, 0);
        compare(grid.letterStrip.letters.length, 3);
        compare(grid.letterStrip.letters[0], "A");
        compare(grid.letterStrip.letters[1], "M");
        compare(grid.letterStrip.letters[2], "Z");
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);

        pressKey(Qt.Key_Left);
        verify(grid.letterStrip.activeFocus);
        verify(grid.letterStrip.repeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Down);
        compare(grid.letterStrip.currentIndex, 1);
        compare(activeFocusLeaves(grid), 1);
        compare(visibleFocusRings(grid), 1);
        pressKey(Qt.Key_Return);
        compare(grid.grid.currentIndex, 1);
        verify(grid.grid.tileAt(1).activeFocus);
        compare(grid.grid.tileAt(1).title, "Mildred");
        const activated = [];
        grid.seriesActivated.connect(function(index, item) {
            activated.push({ index: index, id: item.publicId });
        });
        pressKey(Qt.Key_Return);
        compare(activated.length, 1);
        compare(activated[0].id, "series-m");
    }

    /** The text fields and pictures of the head of a film's page that are seen, by their place on the page. */
    function boxOf(item, page) {
        const box = item.mapToItem(page, 0, 0, item.width, item.height);
        return { left: box.x, top: box.y, right: box.x + box.width, bottom: box.y + box.height };
    }

    function overlap(a, b) {
        return a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
    }

    function test_the_poster_stands_beside_the_title_data() {
        const longTitle = "The Extraordinarily Long and Slightly Damp Expedition of Captain Aurelia Fennimore-Quist to the Very Last Lighthouse";
        // What is left of a screen beside the rail and within the safe area.
        const sizes = [["1280x720", 816, 612], ["1920x1080", 1456, 972], ["3840x2160", 3376, 2052]];
        const films = [
            ["short title", {}],
            ["long title", { title: longTitle }],
            ["without a poster", { posterUrl: null }],
            ["without a backdrop", { backdropUrl: null }],
            ["long title without both", { title: longTitle, posterUrl: null, backdropUrl: null }]
        ];
        const rows = [];
        for (const [size, width, height] of sizes) {
            for (const [film, changes] of films) rows.push({ tag: size + ", " + film, width: width, height: height, changes: changes });
        }
        return rows;
    }

    function test_the_poster_stands_beside_the_title(data) {
        const screen = create(movieDetailComponent, {
            width: data.width, height: data.height, credits: sampleCredits(),
            movie: facts.movie(Object.assign(resumableMovie(), data.changes))
        });
        screen.focusInitial();
        waitForRendering(screen);

        const poster = screen.posterImage;
        const title = boxOf(screen.header.titleText, screen);
        const hasPoster = data.changes.posterUrl === undefined;
        compare(poster.visible, hasPoster);
        const texts = [screen.header.titleText, screen.resumePositionLabel, screen.overviewLabel, screen.header.primaryButton,
            screen.header.secondaryButton, screen.header.backButton].filter(item => item.visible);
        compare(texts.length, 6);
        if (hasPoster) {
            const box = boxOf(poster, screen);
            for (const text of texts) verify(!overlap(box, boxOf(text, screen)), "the poster covers " + text);
            verify(title.left >= box.right);
            verify(title.top >= box.top && title.top < box.bottom);
        } else {
            compare(title.left, Theme.space.md);
        }
        if (screen.backdropImage.visible) verify(!overlap(boxOf(screen.backdropImage, screen), title));
        else verify(data.changes.backdropUrl === null || data.height < 800);
        for (const text of texts) {
            const box = boxOf(text, screen);
            verify(box.right <= data.width && box.bottom <= data.height, text + " is on the page");
        }
        for (let i = 0; i < texts.length; ++i) {
            for (let j = i + 1; j < texts.length; ++j) verify(!overlap(boxOf(texts[i], screen), boxOf(texts[j], screen)));
        }
        verify(screen.header.primaryButton.activeFocus);
    }

    function test_the_poster_and_the_backdrop_load() {
        const screen = create(movieDetailComponent, { width: 1456, movie: facts.movie(resumableMovie()), credits: [] });
        tryCompare(screen.posterImage.image, "status", Image.Ready);
        tryCompare(screen.backdropImage.image, "status", Image.Ready);
        compare(screen.posterImage.width / screen.posterImage.height, 2 / 3);
    }

    function test_films_and_series_show_their_posters() {
        const movies = sampleMovies(3).map(movie => Object.assign(movie, { posterUrl: "image://sized/" + movie.publicId }));
        const movieGrid = create(movieGridComponent, { movies: movies });
        compare(movieGrid.grid.tileKind, "poster");
        tryVerify(() => movieGrid.grid.tileAt(1) !== null);
        tryCompare(movieGrid.grid.tileAt(1).artwork.image, "status", Image.Ready);

        const shows = sampleSeriesList().map(show => Object.assign(show, { posterUrl: "image://sized/" + show.publicId }));
        const seriesGrid = create(seriesGridComponent, { series: shows });
        compare(seriesGrid.grid.tileKind, "poster");
        tryVerify(() => seriesGrid.grid.tileAt(1) !== null);
        tryCompare(seriesGrid.grid.tileAt(1).artwork.image, "status", Image.Ready);

        const begun = viewingItem("episode", "episode-s2e5", { title: "Troy", seriesTitle: "Severance", posterUrl: "image://sized/series", positionSeconds: 740 });
        const home = create(tvHomeComponent, { continueWatching: [begun], upNext: [] });
        tryVerify(() => home.continueWatchingRow.tileAt(0) !== null);
        tryCompare(home.continueWatchingRow.tileAt(0).artwork.image, "status", Image.Ready);
        compare(home.continueWatchingRow.tileAt(0).detail, "Resume at 12:20");
    }

    function test_every_part_of_a_start_page_comes_into_view_with_the_focus() {
        const begun = [viewingItem("movie", "movie-arrival", { positionSeconds: 2525 })];
        const next = [viewingItem("episode", "episode-s2e5", { title: "Troy", seriesTitle: "Severance", seasonNumber: 2, episodeNumber: 5 })];
        const home = create(moviesHomeComponent, { width: 1456, continueWatching: begun, upNext: next });
        waitForRendering(home);
        home.focusInitial();
        const inView = item => {
            const box = boxOf(item.focusRing, home);
            return box.top >= 0 && box.bottom <= home.height;
        };
        verify(inView(home.continueWatchingRow.tileAt(0)));
        pressKey(Qt.Key_Down);
        verify(home.upNextRow.tileAt(0).activeFocus && inView(home.upNextRow.tileAt(0)));
        pressKey(Qt.Key_Down);
        verify(home.browseButton.activeFocus && inView(home.browseButton), "the button at the end");
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Up);
        verify(inView(home.continueWatchingRow.tileAt(0)));
        verify(boxOf(home.continueWatchingRow, home).top >= home.titleText.height, "with its title");
    }

    function test_left_and_right_open_the_season_beside() {
        const episodes = sampleEpisodes();
        const screen = create(seriesDetailComponent, { series: facts.series(sampleSeries(true), episodes), episodes: episodes });
        screen.focusInitial();
        pressKey(Qt.Key_Down);
        compare(screen.selectedSeasonId, "season-1");
        pressKey(Qt.Key_Right);
        compare(screen.selectedSeasonId, "season-2");
        compare(screen.visibleEpisodes[0].publicId, "episode-s2e5");
        verify(screen.seasonRepeater.itemAt(1).activeFocus);
        pressKey(Qt.Key_Left);
        compare(screen.selectedSeasonId, "season-1");
    }

    function test_a_long_season_loads_the_stills_near_its_window_and_shows_the_whole_focused_row() {
        const episodes = Array.from({ length: 120 }, (_, i) => facts.episode({
            publicId: "episode-" + i, name: "Episode " + i, stillUrl: "image://sized/still-" + i, seasonNumber: 1, episodeNumber: i + 1,
            seasonPublicId: "season-1", videos: []
        }));
        const screen = create(seriesDetailComponent, { width: 1456, series: facts.series(sampleSeries(true), episodes), episodes: episodes });
        waitForRendering(screen);
        const list = screen.episodeList;
        const rows = () => episodes.map((_, i) => list.rowAt(i)).filter(row => row !== null).length;
        verify(rows() <= 14, rows() + " rows");
        screen.focusEpisode(60);
        const row = list.rowAt(60);
        verify(row.activeFocus);
        compare(list.rowAt(0), null);
        verify(rows() <= 18, rows() + " rows");
        const ring = row.focusRing.mapToItem(list, 0, 0, row.focusRing.width, row.focusRing.height);
        verify(ring.x >= 0 && ring.y >= 0 && ring.x + ring.width <= list.width && ring.y + ring.height <= list.height, "nothing cuts the row");
    }

    function test_every_page_begins_at_the_same_place() {
        const film = create(movieDetailComponent, { width: 1456, movie: facts.movie(resumableMovie()), credits: [] });
        const show = create(seriesDetailComponent, { width: 1456, series: sampleSeries(false), episodes: sampleEpisodes() });
        const home = create(moviesHomeComponent, { width: 1456, continueWatching: [viewingItem("movie", "movie-1", {})] });
        const inset = Theme.space.md;
        compare(boxOf(film.posterImage, film).left, inset);
        compare(boxOf(film.overviewLabel, film).left, inset);
        compare(boxOf(show.header, show).left, inset);
        compare(boxOf(home.titleText, home).left, inset);
        for (const page of [film, show]) {
            const last = page.header.primaryButton;
            compare(boxOf(page.header, page).right, 1456 - inset);
            verify(boxOf(last, page).right <= 1456 - inset);
        }
    }

    function test_a_title_stays_beside_its_poster_in_every_script() {
        const screen = create(movieDetailComponent, {
            width: 1456, credits: [{ name: "ليلى حداد", castLine: "الراوية" }],
            movie: facts.movie(Object.assign(resumableMovie(), { title: "ليلة طويلة على النهر", genres: [{ slug: "a", name: "דרמה" }] }))
        });
        waitForRendering(screen);
        const head = Array.from(screen.header.titleText.parent.children).filter(item => item.lineCount !== undefined && item.visible);
        compare(head.length, 4, "the title, the facts, the genres and the position");
        for (const text of head.concat(screen.castList.repeater.itemAt(0).children[0])) {
            compare(text.effectiveHorizontalAlignment, Text.AlignLeft, text.text);
        }
    }

    function test_the_focused_poster_of_a_grid_is_whole_data() {
        return [{ tag: "720p", width: 816, height: 612 }, { tag: "1080p", width: 1456, height: 972 }, { tag: "2160p", width: 3376, height: 2052 }];
    }

    function test_the_focused_poster_of_a_grid_is_whole(data) {
        const page = create(movieGridComponent, { width: data.width, height: data.height, movies: sampleMovies(60) });
        waitForRendering(page);
        const grid = page.grid;
        for (const index of [0, grid.effectiveColumns, 59]) {
            grid.focusIndex(index);
            const tile = grid.tileAt(index);
            verify(tile.activeFocus);
            const ring = boxOf(tile.focusRing, grid.viewport);
            verify(ring.top >= 0 && ring.bottom <= grid.viewport.height, [ring.top, ring.bottom] + " in " + grid.viewport.height);
        }
    }
}
