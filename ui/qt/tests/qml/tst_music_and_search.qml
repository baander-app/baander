import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "MusicAndSearch"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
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

    function mediaItem(kind, publicId, title, subtitle, extra) {
        const item = { kind: kind, publicId: publicId, title: title, subtitle: subtitle };
        if (extra) {
            for (const key in extra) item[key] = extra[key];
        }
        return item;
    }

    function sampleHomeRows() {
        return [
            {
                id: "recentlyPlayed",
                title: "Recently played",
                shape: "square",
                items: [
                    mediaItem("album", "album-recent-1", "Waterloo", "ABBA"),
                    mediaItem("album", "album-recent-2", "Arrival", "ABBA")
                ]
            },
            {
                id: "recentlyAdded",
                title: "Recently added",
                shape: "square",
                items: [mediaItem("album", "album-new-1", "Voyage", "ABBA")]
            },
            {
                id: "notPlayed",
                title: "Not played in a while",
                shape: "square",
                items: [
                    mediaItem("album", "album-old-1", "Ring Ring", "ABBA"),
                    mediaItem("album", "album-old-2", "People Need Love", "ABBA")
                ]
            },
            {
                id: "favourites",
                title: "Favourites",
                shape: "square",
                items: [mediaItem("album", "album-fav-1", "Gold", "ABBA")]
            }
        ];
    }

    function sampleGridItems() {
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWX";
        const items = [];
        for (let i = 0; i < letters.length; ++i) {
            items.push(mediaItem("album", "album-" + (i + 10),
                letters.charAt(i) + " title " + (i + 1), "Artist " + (i + 1)));
        }
        return items;
    }

    Component {
        id: fakeHomeComponent

        QtObject {
            property var rows: []
            property string state: "ready"
            property string errorMessage: ""
            property int reloadCount: 0

            function reload() {
                reloadCount += 1;
            }
        }
    }

    Component {
        id: fakeGridComponent

        QtObject {
            property string kind: "albums"
            property var items: []
            property string state: "ready"
            property string errorMessage: ""
            property int loadCount: 0
            property int reloadCount: 0

            function load(kind) {
                loadCount += 1;
                this.kind = kind;
            }

            function reload() {
                reloadCount += 1;
            }
        }
    }

    Component {
        id: fakeDetailComponent

        QtObject {
            property string kind: ""
            property string publicId: ""
            property string title: ""
            property string subtitle: ""
            property string description: ""
            property var artworkUrls: []
            property var tracks: []
            property var albums: []
            property string state: "loading"
            property string errorMessage: ""
            property int loadCount: 0
            property int playCount: 0
            property var queue: null
            property var requested: []

            function load(kind, publicId) {
                loadCount += 1;
                this.kind = kind;
                this.publicId = publicId;
                if (kind === "playlist" && publicId === "playlist-1") {
                    title = "Road Trip";
                    subtitle = "2 songs";
                    description = "Drive music";
                    tracks = [
                        mediaItem("song", "song-1", "Track One", "ABBA", { albumId: "album-1", available: true }),
                        mediaItem("song", "song-2", "Track Two", "ABBA", { albumId: "album-2", available: true })
                    ];
                    albums = [];
                } else {
                    title = "Loaded " + kind;
                    subtitle = publicId;
                    description = "";
                    tracks = [mediaItem("song", "track-1", "Track One", "Artist", { albumId: "album-1", available: true })];
                    albums = [];
                }
                state = "ready";
                errorMessage = "";
                requested.push(kind + ":" + publicId);
            }

            function reload() {
                load(kind, publicId);
            }

            function play() {
                playCount += 1;
                if (queue && typeof queue.startPlaylist === "function") queue.startPlaylist(publicId, title, tracks);
                return tracks.length > 0;
            }

            function playFrom(index) {
                playCount += 1;
                if (queue && typeof queue.startPlaylist === "function") {
                    queue.startPlaylist(publicId, title, tracks);
                    if (typeof queue.playAt === "function") queue.playAt(index);
                }
                return tracks.length > 0;
            }
        }
    }

    /** As the real one, it is empty and loading until the server answers. */
    Component {
        id: waitingDetailComponent

        QtObject {
            property string kind: ""
            property string publicId: ""
            property string title: ""
            property string subtitle: ""
            property string description: ""
            property var artworkUrls: []
            property var tracks: []
            property var albums: []
            property string state: "loading"
            property string errorMessage: ""

            function load(kind, publicId) {
                this.kind = kind;
                this.publicId = publicId;
                title = "";
                tracks = [];
                albums = [];
                state = "loading";
            }

            function answer() {
                title = kind + " " + publicId;
                tracks = many("song", 30);
                albums = kind === "artist" ? many("album", 8) : [];
                state = "ready";
            }
        }
    }

    Component {
        id: fakeSearchComponent

        QtObject {
            property string query: ""
            property var groups: []
            property var results: []
            property string state: "idle"
            property string errorMessage: ""
            property string lastQuery: ""
            property int searchCount: 0

            function search(text) {
                searchCount += 1;
                query = text;
                lastQuery = text;
                if (text === "abba") {
                    groups = [
                        {
                            id: "albums",
                            title: "Albums",
                            kind: "albums",
                            items: [mediaItem("album", "album-abba", "ABBA Gold", "ABBA")]
                        },
                        {
                            id: "artists",
                            title: "Artists",
                            kind: "artists",
                            items: [mediaItem("artist", "artist-abba", "ABBA", "Swedish band")]
                        },
                        {
                            id: "songs",
                            title: "Songs",
                            kind: "songs",
                            items: [mediaItem("song", "song-abba", "Dancing Queen", "ABBA", { albumId: "album-abba" })]
                        }
                    ];
                    results = groups[0].items.concat(groups[1].items, groups[2].items);
                    state = "ready";
                    errorMessage = "";
                } else {
                    groups = [];
                    results = [];
                    state = "noResults";
                    errorMessage = "";
                }
            }

            function clear() {
                query = "";
                groups = [];
                results = [];
                state = "idle";
                errorMessage = "";
            }

            function retry() {
                if (lastQuery.length > 0) search(lastQuery);
            }
        }
    }

    Component {
        id: fakeQueueComponent

        QtObject {
            property var queue: []
            property int currentIndex: 0
            property bool playing: false
            property string sourceId: ""
            property string sourceTitle: ""
            property string currentTitle: ""
            property string currentSubtitle: ""
            property var started: []

            function startPlaylist(playlistId, name, tracks) {
                sourceId = playlistId;
                sourceTitle = name;
                queue = tracks;
                currentIndex = 0;
                playing = true;
                currentTitle = tracks.length > 0 ? tracks[0].title : "";
                currentSubtitle = tracks.length > 0 ? tracks[0].subtitle : "";
                started.push(playlistId);
            }

            function playAt(index) {
                currentIndex = index;
                if (index >= 0 && index < queue.length) {
                    currentTitle = queue[index].title || "";
                    currentSubtitle = queue[index].subtitle || "";
                }
            }
        }
    }

    Component {
        id: musicHomeScreenComponent

        MusicHomeScreen {
            width: 1728
            height: 972
        }
    }

    Component {
        id: gridScreenComponent

        CatalogGridScreen {
            width: 1728
            height: 972
        }
    }

    Component {
        id: detailScreenComponent

        CatalogDetailScreen {
            width: 1456
            height: 972
        }
    }

    Component {
        id: searchScreenComponent

        SearchScreen {
            width: 1456
            height: 972
        }
    }

    Component {
        id: libraryRootComponent

        LibraryRoot {
            width: 1728
            height: 972
            nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue })
        }
    }

    Component {
        id: stackHostComponent

        FocusScope {
            id: host
            width: 1728
            height: 972
            property alias stack: stack

            NavigationStack {
                id: stack
                anchors.fill: parent
            }
        }
    }

    Component {
        id: dummyDetailComponent

        FocusScope {
            property alias button: button

            function focusInitial() {
                button.forceActiveFocus();
            }

            FocusButton {
                id: button
                anchors.centerIn: parent
                text: "Detail"
            }
        }
    }

    function test_music_home_shows_four_rows_and_hides_empty_rows() {
        const fake = create(fakeHomeComponent, { state: "ready", rows: sampleHomeRows() });
        const screen = create(musicHomeScreenComponent, { homeModel: fake });
        verify(screen !== null);
        wait(0);

        compare(screen.visibleRows.length, 4);
        compare(screen.rowRepeater.count, 4);
        compare(screen.rowRepeater.itemAt(0).title, "Recently played");
        compare(screen.rowRepeater.itemAt(1).title, "Recently added");
        compare(screen.rowRepeater.itemAt(2).title, "Not played in a while");
        compare(screen.rowRepeater.itemAt(3).title, "Favourites");
        compare(screen.rowRepeater.itemAt(0).count, 2);

        screen.focusInitial();
        wait(0);
        verify(screen.rowRepeater.itemAt(0).tileAt(0).activeFocus);
        compare(activeFocusLeaves(screen), 1);
        compare(visibleFocusRings(screen), 1);

        pressKey(Qt.Key_Up);
        verify(screen.headerRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Right);
        verify(screen.headerRepeater.itemAt(1).activeFocus);
        const requested = [];
        screen.gridRequested.connect(function(kind) { requested.push(kind); });
        pressKey(Qt.Key_Return);
        compare(requested.join(","), "artists");
        compare(activeFocusLeaves(screen), 1);

        const rows = sampleHomeRows();
        rows[2].items = [];
        fake.rows = rows;
        wait(0);
        compare(fake.rows.length, 4);
        compare(screen.visibleRows.length, 3);
        compare(screen.rowRepeater.count, 3);
        compare(screen.rowRepeater.itemAt(2).title, "Favourites");
    }

    function test_music_home_loading_empty_and_error_states() {
        const fake = create(fakeHomeComponent, { state: "loading", rows: [] });
        const screen = create(musicHomeScreenComponent, { homeModel: fake });
        verify(screen !== null);
        wait(0);

        verify(screen.stateView.visible);
        verify(screen.stateView.loading);
        compare(screen.stateView.placeholderRepeater.count, 4);
        compare(activeFocusLeaves(screen) <= 1, true);

        fake.state = "emptyHome";
        wait(0);
        compare(screen.stateView.headingText.text, "Your library is empty");
        compare(screen.stateView.actionButton.text, "Browse A–Z grids");
        screen.focusInitial();
        wait(0);
        verify(screen.stateView.actionButton.activeFocus);
        compare(activeFocusLeaves(screen), 1);
        const requested = [];
        screen.gridRequested.connect(function(kind) { requested.push(kind); });
        pressKey(Qt.Key_Return);
        compare(requested[0], "albums");

        fake.state = "rowError";
        fake.errorMessage = "This row could not be loaded.";
        wait(0);
        verify(screen.stateView.retryButton.visible);
        screen.focusInitial();
        wait(0);
        verify(screen.stateView.retryButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(fake.reloadCount, 1);
    }

    function test_music_home_back_restores_focus_and_scroll() {
        const fake = create(fakeHomeComponent, { state: "ready", rows: sampleHomeRows() });
        const host = create(stackHostComponent);
        verify(host !== null);
        const screen = host.stack.push(musicHomeScreenComponent, { homeModel: fake });
        verify(screen !== null);
        tryVerify(function() { return screen.rowsFlickable.contentHeight > screen.rowsFlickable.height; });

        compare(host.stack.depth, 1);
        compare(activeFocusLeaves(host), 1);
        verify(screen.rowRepeater.itemAt(0).tileAt(0).activeFocus);

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        verify(screen.rowRepeater.itemAt(2).tileAt(1).activeFocus);
        verify(screen.rowsFlickable.contentY > 0);
        const savedY = screen.rowsFlickable.contentY;
        const savedFocus = host.Window.activeFocusItem;
        compare(visibleFocusRings(host), 1);

        host.stack.push(dummyDetailComponent);
        wait(0);
        compare(host.stack.depth, 2);
        verify(host.stack.currentScreen.button.activeFocus);
        compare(activeFocusLeaves(host), 1);

        pressKey(Qt.Key_Escape);
        compare(host.stack.depth, 1);
        verify(screen.visible);
        compare(host.Window.activeFocusItem, savedFocus);
        verify(savedFocus.activeFocus);
        verify(savedFocus.focusRing.visible);
        compare(screen.rowsFlickable.contentY, savedY);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);
    }

    function test_grid_jumps_by_letter_emits_activation_and_restores_focus_from_detail() {
        const fake = create(fakeGridComponent, { kind: "albums", state: "ready", items: sampleGridItems() });
        const host = create(stackHostComponent, { width: 1200, height: 450 });
        verify(host !== null);
        const screen = host.stack.push(gridScreenComponent, { gridModel: fake, kind: "albums" });
        verify(screen !== null);
        wait(0);

        compare(screen.mediaGrid.title, "Albums A–Z");
        verify(screen.mediaGrid.visible);
        screen.focusInitial();
        wait(0);
        compare(screen.mediaGrid.currentIndex, 0);
        verify(screen.mediaGrid.tileAt(0).activeFocus);
        compare(activeFocusLeaves(host), 1);

        pressKey(Qt.Key_Left);
        verify(screen.mediaGrid.letterStrip.activeFocus);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        compare(screen.mediaGrid.letterStrip.letters[screen.mediaGrid.letterStrip.currentIndex], "C");
        pressKey(Qt.Key_Return);
        compare(screen.mediaGrid.currentIndex, 2);
        verify(screen.mediaGrid.tileAt(2).activeFocus);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        compare(screen.mediaGrid.currentIndex, 11);
        const savedY = screen.mediaGrid.flickable.contentY;
        verify(savedY > 0);
        const savedFocus = host.Window.activeFocusItem;

        host.stack.push(dummyDetailComponent);
        wait(0);
        verify(host.stack.currentScreen.button.activeFocus);

        pressKey(Qt.Key_Escape);
        compare(host.stack.depth, 1);
        verify(screen.visible);
        compare(screen.mediaGrid.currentIndex, 11);
        compare(screen.mediaGrid.flickable.contentY, savedY);
        compare(host.Window.activeFocusItem, savedFocus);
        verify(savedFocus.activeFocus);
        verify(savedFocus.focusRing.visible);
        compare(activeFocusLeaves(host), 1);
        compare(visibleFocusRings(host), 1);

        const activated = [];
        screen.itemActivated.connect(function(kind, publicId, item) {
            activated.push(kind + ":" + publicId);
        });
        pressKey(Qt.Key_Return);
        compare(activated.length, 1);
        compare(activated[0], "album:album-21");
    }

    function test_grid_loading_empty_and_error_states() {
        const fake = create(fakeGridComponent, { kind: "albums", state: "ready", items: [] });
        const screen = create(gridScreenComponent, { gridModel: fake, kind: "albums" });
        verify(screen !== null);
        wait(0);

        fake.state = "loading";
        wait(0);
        verify(screen.stateView.visible);
        verify(screen.stateView.loading);

        fake.state = "empty";
        wait(0);
        verify(screen.stateView.visible);
        compare(screen.stateView.headingText.text, "No albums yet");

        fake.state = "serverUnreachable";
        fake.errorMessage = "The server cannot be reached.";
        wait(0);
        verify(screen.stateView.retryButton.visible);
        compare(screen.stateView.messageText.text, "The server cannot be reached.");
        screen.focusInitial();
        wait(0);
        verify(screen.stateView.retryButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(fake.reloadCount, 1);
        compare(activeFocusLeaves(screen), 1);
    }

    function test_search_abba_lists_music_and_ok_opens_detail() {
        const fakeHome = create(fakeHomeComponent, { state: "ready", rows: sampleHomeRows() });
        const fakeGrid = create(fakeGridComponent, { kind: "albums", state: "ready", items: [] });
        const fakeDetail = create(fakeDetailComponent);
        const fakeSearch = create(fakeSearchComponent);
        const fakeQueue = create(fakeQueueComponent);
        fakeDetail.queue = fakeQueue;

        const root = create(libraryRootComponent, {
            homeModel: fakeHome,
            gridModel: fakeGrid,
            detailModel: fakeDetail,
            searchModel: fakeSearch,
            playbackQueue: fakeQueue
        });
        verify(root !== null);
        wait(0);
        compare(root.currentScreenName(), "musicHomeScreen");

        root.openSearch();
        wait(0);
        const searchScreen = root.currentScreen;
        verify(searchScreen !== null);
        compare(searchScreen.objectName, "searchScreen");
        searchScreen.searchDelay = 0;
        verify(searchScreen.keyboard.keyRepeater.itemAt(0).activeFocus);

        pressKey(Qt.Key_Return); // a
        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Return); // b
        pressKey(Qt.Key_Return); // b
        pressKey(Qt.Key_Left);
        pressKey(Qt.Key_Return); // a
        wait(0);

        compare(searchScreen.query, "abba");
        compare(fakeSearch.lastQuery, "abba");
        compare(fakeSearch.state, "ready");
        compare(searchScreen.groupRepeater.count, 3);
        compare(searchScreen.groupRepeater.itemAt(0).title, "Albums");
        compare(searchScreen.groupRepeater.itemAt(1).title, "Artists");
        compare(searchScreen.groupRepeater.itemAt(2).title, "Songs");
        verify(searchScreen.resultsFlickable.visible);

        for (let i = 0; i < 7; ++i) pressKey(Qt.Key_Down);
        verify(searchScreen.groupRepeater.itemAt(0).tileAt(0).activeFocus);
        compare(searchScreen.activeGroupIndex, 0);
        compare(activeFocusLeaves(root), 1);
        compare(visibleFocusRings(root), 1);

        const albumTile = searchScreen.groupRepeater.itemAt(0).tileAt(0);
        pressKey(Qt.Key_Return);
        wait(0);
        const detailScreen = root.currentScreen;
        compare(detailScreen.objectName, "catalogDetailScreen");
        compare(fakeDetail.loadCount >= 1, true);
        compare(fakeDetail.kind, "album");
        compare(fakeDetail.publicId, "album-abba");
        compare(detailScreen.title, "Loaded album");
        verify(detailScreen.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(root), 1);

        pressKey(Qt.Key_Escape);
        wait(0);
        compare(root.currentScreen.objectName, "searchScreen");
        compare(searchScreen.query, "abba");
        compare(root.Window.activeFocusItem, albumTile);
        verify(albumTile.activeFocus);
        compare(activeFocusLeaves(root), 1);

        searchScreen.keyboard.text = "zzzz";
        wait(0);
        compare(fakeSearch.lastQuery, "zzzz");
        compare(searchScreen.state, "noResults");
        verify(searchScreen.messageState.visible);
        compare(searchScreen.messageState.headingText.text, "No results found");
    }

    function test_play_playlist_detail_starts_playback_and_opens_now_playing() {
        const fakeHome = create(fakeHomeComponent, { state: "ready", rows: sampleHomeRows() });
        const fakeGrid = create(fakeGridComponent, { kind: "albums", state: "ready", items: [] });
        const fakeDetail = create(fakeDetailComponent);
        const fakeSearch = create(fakeSearchComponent);
        const fakeQueue = create(fakeQueueComponent);
        fakeDetail.queue = fakeQueue;
        fakeDetail.kind = "playlist";
        fakeDetail.publicId = "playlist-1";
        fakeDetail.title = "Road Trip";
        fakeDetail.subtitle = "2 songs";
        fakeDetail.description = "Drive music";
        fakeDetail.tracks = [
            mediaItem("song", "song-1", "Track One", "ABBA", { albumId: "album-1", available: true }),
            mediaItem("song", "song-2", "Track Two", "ABBA", { albumId: "album-2", available: true })
        ];
        fakeDetail.albums = [];
        fakeDetail.state = "ready";

        const root = create(libraryRootComponent, {
            homeModel: fakeHome,
            gridModel: fakeGrid,
            detailModel: fakeDetail,
            searchModel: fakeSearch,
            playbackQueue: fakeQueue
        });
        verify(root !== null);
        wait(0);

        root.openDetail("playlist", "playlist-1");
        wait(0);
        const detailScreen = root.currentScreen;
        compare(detailScreen.objectName, "catalogDetailScreen");
        compare(fakeDetail.loadCount, 0);
        compare(detailScreen.title, "Road Trip");
        compare(detailScreen.subtitle, "2 songs");
        compare(detailScreen.trackList.count, 2);
        compare(detailScreen.header.artworkUrls.length, 0);
        verify(detailScreen.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(root), 1);
        compare(visibleFocusRings(root), 1);

        pressKey(Qt.Key_Return);
        wait(0);
        compare(fakeDetail.playCount, 1);
        compare(fakeQueue.started.length, 1);
        compare(fakeQueue.started[0], "playlist-1");
        compare(fakeQueue.queue.length, 2);
        compare(fakeQueue.currentTitle, "Track One");
        compare(root.currentScreen.objectName, "nowPlayingScreen");
        const nowPlaying = root.currentScreen;
        compare(nowPlaying.titleText.text, "Track One");
        compare(nowPlaying.sourceText.text, "Road Trip");
        compare(nowPlaying.queueText.text, "2 tracks in the queue");
        compare(activeFocusLeaves(root), 1);

        pressKey(Qt.Key_Escape);
        wait(0);
        compare(root.currentScreen.objectName, "catalogDetailScreen");
        verify(detailScreen.visible);
        verify(detailScreen.header.primaryButton.activeFocus);
        compare(activeFocusLeaves(root), 1);
        compare(visibleFocusRings(root), 1);
    }

    function test_the_page_of_an_item_shows_its_pictures() {
        const covers = ["image://sized/1", "image://sized/2", "image://sized/3", "image://sized/4"];
        const track = i => mediaItem("song", "song-" + i, "Track " + i, "ABBA", { artworkUrl: "image://sized/song-" + i });
        const detail = create(fakeDetailComponent, {
            kind: "playlist", publicId: "playlist-1", title: "Road Trip", artworkUrls: covers, state: "ready",
            tracks: Array.from({ length: 200 }, (_, i) => track(i))
        });
        const screen = create(detailScreenComponent, { detailModel: detail, kind: "playlist", publicId: "playlist-1" });
        waitForRendering(screen);
        compare(findChild(screen.header, "headerArtwork").quarters.count, 4);
        const coverOf = row => findChild(row, "trackCover");
        verify(coverOf(screen.trackList.rowAt(0)).visible);
        tryCompare(coverOf(screen.trackList.rowAt(0)).image, "status", Image.Ready);
        const rows = detail.tracks.map((_, i) => screen.trackList.rowAt(i)).filter(row => row !== null).length;
        verify(rows <= 14, rows + " of 200 songs load their cover");

        // The songs of an album have the cover of its head.
        detail.kind = "album";
        detail.artworkUrls = [covers[0]];
        verify(!coverOf(screen.trackList.rowAt(0)).visible);
        compare(coverOf(screen.trackList.rowAt(0)).hasSource, false);
        tryCompare(findChild(screen.header, "headerArtwork").image, "status", Image.Ready);
    }

    function test_rows_of_a_search_have_the_shape_of_their_pictures() {
        const search = create(fakeSearchComponent, {
            state: "ready", query: "a",
            groups: [
                { id: "songs", title: "Songs", kind: "songs", shape: "square", items: [mediaItem("song", "song-1", "Dancing Queen", "ABBA", { artworkUrl: "image://sized/cover" })] },
                { id: "movies", title: "Movies", kind: "movies", shape: "poster", items: [mediaItem("movie", "movie-1", "Arrival", "2016", { artworkUrl: "image://sized/poster" })] }
            ]
        });
        const screen = create(searchScreenComponent, { searchModel: search });
        waitForRendering(screen);
        const shapes = [0, 1].map(i => screen.groupRepeater.itemAt(i).tileAt(0).artwork);
        compare(shapes[0].width, shapes[0].height);
        compare(shapes[1].width / shapes[1].height, 2 / 3);
        tryCompare(shapes[0].image, "status", Image.Ready);
        tryCompare(shapes[1].image, "status", Image.Ready);
    }

    function many(kind, count) {
        return Array.from({ length: count }, (_, i) => mediaItem(kind, kind + "-" + i, "Name " + i, "Artist", { artworkUrl: "image://sized/" + kind + i }));
    }

    /** What is left beside the rail and within the safe area of a screen of 720, 1080 and 2160 lines. */
    function pageSizes() {
        return [{ tag: "720p", width: 816, height: 612 }, { tag: "1080p", width: 1456, height: 972 }, { tag: "2160p", width: 3376, height: 2052 }];
    }

    /** The focused control with its ring is on the page, and nothing that is seen cuts it. */
    function verifyWhole(page, focused) {
        verify(focused.activeFocus, "the focus is where it is expected");
        const ring = focused.focusRing.mapToItem(page, 0, 0, focused.focusRing.width, focused.focusRing.height);
        for (let item = focused; item !== page; item = item.parent) {
            verify(item.opacity === 1 && item.visible, item + " is seen");
            if (!item.clip) continue;
            const window = item.mapToItem(page, 0, 0, item.width, item.height);
            verify(ring.y >= window.y - 0.5 && ring.y + ring.height <= window.y + window.height + 0.5,
                [ring.y, ring.y + ring.height] + " in " + [window.y, window.y + window.height]);
        }
        verify(ring.y + ring.height <= page.height + 0.5, ring.y + ring.height + " of " + page.height);
        // Above the page is the safe area, which the ring of a button at the top may reach into.
        verify(ring.y >= -Theme.space.md, ring.y);
    }

    function test_the_page_of_an_artist_fits_data() {
        return pageSizes();
    }

    function test_the_page_of_an_artist_fits(data) {
        const detail = create(fakeDetailComponent, { kind: "artist", publicId: "a", title: "Mira Solberg", state: "ready", tracks: many("song", 30), albums: many("album", 8) });
        const screen = create(detailScreenComponent, { width: data.width, height: data.height, detailModel: detail, kind: "artist", publicId: "a" });
        waitForRendering(screen);
        screen.focusInitial();
        verifyWhole(screen, screen.header.primaryButton);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Right);
        verifyWhole(screen, screen.albumsRow.tileAt(1));
        for (let i = 0; i < 12; ++i) {
            pressKey(Qt.Key_Down);
            verifyWhole(screen, screen.trackList.rowAt(i));
        }
        verify(screen.trackList.height >= 4 * screen.trackList.step, "more than one song is seen");
        for (let i = 0; i < 12; ++i) pressKey(Qt.Key_Up);
        verifyWhole(screen, screen.albumsRow.tileAt(1));
        pressKey(Qt.Key_Up);
        verifyWhole(screen, screen.header.primaryButton);
    }

    function test_every_row_of_the_music_home_fits_data() {
        return pageSizes();
    }

    function test_every_row_of_the_music_home_fits(data) {
        const rows = ["a", "b", "c"].map(id => ({ id: id, title: id, shape: "square", items: many("album", 9) }));
        const screen = create(musicHomeScreenComponent, { width: data.width, height: data.height, homeModel: create(fakeHomeComponent, { rows: rows }) });
        waitForRendering(screen);
        screen.focusInitial();
        const headTop = () => screen.headerBar.mapToItem(screen, 0, 0).y;
        for (const next of [Qt.Key_Down, Qt.Key_Down, Qt.Key_Up, Qt.Key_Up, 0]) {
            const row = screen.rowRepeater.itemAt(screen.currentRowIndex);
            verifyWhole(screen, row.tileAt(0));
            verify(row.mapToItem(screen, 0, 0).y >= 0, "its title is on the page");
            verify(headTop() === 0 || headTop() + screen.headerBar.height <= 0, "the head of the page is whole or gone");
            if (next) pressKey(next);
        }
        pressKey(Qt.Key_Up);
        verifyWhole(screen, screen.headerRepeater.itemAt(0));
        compare(headTop(), 0);
    }

    function test_the_search_fits_data() {
        return pageSizes();
    }

    function test_the_search_fits(data) {
        const groups = ["albums", "artists", "songs"].map(id => ({ id: id, title: id, kind: id, shape: "square", items: many("album", 9) }));
        const search = create(fakeSearchComponent);
        const screen = create(searchScreenComponent, { width: data.width, height: data.height, searchModel: search });
        waitForRendering(screen);
        screen.focusInitial();
        const keyboard = screen.keyboard;
        for (let i = 0; i < keyboard.keyCount; ++i) {
            const key = keyboard.keyRepeater.itemAt(i);
            const box = key.mapToItem(screen, 0, 0, key.width, key.height);
            verify(box.x >= 0 && box.x + box.width <= screen.width && box.y + box.height <= screen.height, keyboard.keys[i]);
            verify(!findText(key).truncated, keyboard.keys[i]);
        }
        const hint = screen.hintText.mapToItem(screen, 0, 0, screen.hintText.width, screen.hintText.height);
        verify(hint.y + hint.height <= screen.height);

        // Every key is reached, and typed text is there to read.
        keyboard.focusKey(keyboard.keys.indexOf("z"));
        pressKey(Qt.Key_Right);
        compare(keyboard.keys[keyboard.activeKeyIndex], "backspace");
        pressKey(Qt.Key_Right);
        compare(keyboard.keys[keyboard.activeKeyIndex], "space");
        pressKey(Qt.Key_Up);
        pressKey(Qt.Key_Down);
        verify(["backspace", "space"].includes(keyboard.keys[keyboard.activeKeyIndex]));
        search.groups = groups;
        search.state = "ready";
        keyboard.text = "name";
        compare(keyboard.previewText.text, "name");

        pressKey(Qt.Key_Down);
        for (let i = 0; i < 3; ++i) {
            const row = screen.groupRepeater.itemAt(i);
            verifyWhole(screen, row.tileAt(0));
            const head = row.mapToItem(screen.resultsFlickable, 0, 0).y;
            verify(head >= 0, "its title is seen");
            pressKey(Qt.Key_Down);
        }
        for (let i = 0; i < 3; ++i) pressKey(Qt.Key_Up);
        verifyWhole(screen, keyboard.keyRepeater.itemAt(keyboard.activeKeyIndex));
        const area = screen.resultsFlickable.mapToItem(screen, 0, 0);
        verify(area.x >= keyboard.x + keyboard.width || area.y >= keyboard.y + keyboard.height, "the results are beside or below it again");
    }

    function findText(item) {
        for (const child of item.children) {
            if (child.lineCount !== undefined) return child;
            const text = findText(child);
            if (text) return text;
        }
        return null;
    }

    function test_an_album_opens_from_its_artist_and_back_leads_to_its_tile() {
        const detail = create(waitingDetailComponent);
        const root = create(libraryRootComponent, {
            homeModel: create(fakeHomeComponent, { rows: sampleHomeRows() }), gridModel: create(fakeGridComponent), detailModel: detail,
            searchModel: create(fakeSearchComponent), playbackQueue: create(fakeQueueComponent)
        });
        root.openDetail("artist", "mira");
        detail.answer();
        const artist = root.currentScreen;
        tryVerify(() => artist.header.primaryButton.activeFocus);
        pressKey(Qt.Key_Down);
        for (let i = 0; i < 6; ++i) pressKey(Qt.Key_Right);
        verify(artist.albumsRow.tileAt(6).activeFocus);
        const place = artist.albumsRow.flickable.contentX;
        verify(place > 0);

        pressKey(Qt.Key_Return);
        compare(detail.kind + " " + detail.publicId, "album album-6");
        detail.answer();
        tryVerify(() => root.currentScreen.header.primaryButton.activeFocus);
        verify(root.currentScreen !== artist);

        pressKey(Qt.Key_Escape);
        compare(root.currentScreen, artist);
        compare(detail.kind + " " + detail.publicId, "artist mira");
        detail.answer();
        tryVerify(() => artist.albumsRow.tileAt(6) !== null && artist.albumsRow.tileAt(6).activeFocus);
        compare(artist.albumsRow.flickable.contentX, place);
        compare(activeFocusLeaves(root), 1);

        // From a song it is the same way.
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        verify(artist.trackList.rowAt(1).activeFocus);
    }

    /** The page's first text or picture from the left. */
    function test_every_page_begins_at_the_same_place() {
        const home = create(musicHomeScreenComponent, { homeModel: create(fakeHomeComponent, { rows: sampleHomeRows() }) });
        const grid = create(gridScreenComponent, { gridModel: create(fakeGridComponent, { items: sampleGridItems() }) });
        const album = create(detailScreenComponent, { detailModel: create(fakeDetailComponent, { kind: "album", publicId: "a", title: "Arrival", state: "ready", tracks: many("song", 3) }), kind: "album", publicId: "a" });
        const search = create(searchScreenComponent, { searchModel: create(fakeSearchComponent) });
        waitForRendering(search);
        const leftOf = (item, page) => item.mapToItem(page, 0, 0).x;
        const inset = Theme.space.md;
        compare(leftOf(findText(home.headerBar), home), inset);
        compare(leftOf(findText(home.rowRepeater.itemAt(0)), home), inset);
        compare(leftOf(findText(grid.mediaGrid), grid), inset);
        compare(leftOf(album.header, album), inset);
        compare(leftOf(album.trackList.rowAt(0), album), inset);
        compare(leftOf(search.keyboard, search), inset);
    }
}
