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
            posterUrl: "",
            backdropUrl: "",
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
            posterUrl: "",
            backdropUrl: "",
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
        compare(screen.header.secondaryActionText, "Start Over");
        verify(screen.header.secondaryButton.visible);
        verify(screen.resumePositionLabel.visible);
        verify(screen.resumePositionLabel.text.indexOf("42:05") >= 0);
        compare(screen.castRepeater.count, 2);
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
        compare(screen.episodeRepeater.count, 1);
        compare(screen.seasonRepeater.itemAt(1).variant, "primary");
        compare(screen.castRepeater.count, 2);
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
        verify(screen.episodeRepeater.itemAt(0).activeFocus);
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
        compare(screen.episodeRepeater.count, 1);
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
        verify(tv.upNextRow.repeater.itemAt(0).activeFocus);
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
        verify(home.continueWatchingRow.repeater.itemAt(0).subtitle.indexOf("Resume at 42:05") >= 0);
        verify(home.continueWatchingRow.repeater.itemAt(0).activeFocus);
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
        verify(home.upNextRow.repeater.itemAt(0).activeFocus);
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
        verify(home.upNextRow.repeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Up);
        verify(home.continueWatchingRow.repeater.itemAt(0).activeFocus);
    }

    function test_grid_activation_jump_and_back_restores_focus_and_scroll() {
        const host = create(stackHostComponent);
        verify(host !== null);
        const stack = host.stack;
        const grid = stack.push(movieGridComponent, { movies: sampleMovies(24) });
        verify(grid !== null);
        wait(0);
        compare(stack.depth, 1);
        verify(grid.grid.tileRepeater.itemAt(0).activeFocus);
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
        verify(grid.grid.tileRepeater.itemAt(1).activeFocus);
        compare(grid.grid.tileRepeater.itemAt(1).title, "Mildred");
        const activated = [];
        grid.seriesActivated.connect(function(index, item) {
            activated.push({ index: index, id: item.publicId });
        });
        pressKey(Qt.Key_Return);
        compare(activated.length, 1);
        compare(activated[0].id, "series-m");
    }
}
