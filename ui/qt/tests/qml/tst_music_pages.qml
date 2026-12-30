import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import Baander.Test

/** The music pages of the TV mode over the client core's names, whose routes a server in this file answers. */
TestCase {
    id: testCase
    name: "MusicPages"
    when: windowShown
    width: 1920
    height: 1080

    /** What is left beside the rail and within the safe area of the canvas. */
    readonly property size page: Qt.size(1412, 972)

    readonly property string longName: "The complete recordings of a very long evening beside the harbour, with everything that was said between the songs"

    /** From this part on the server cannot read a list. */
    property real failsFrom: Infinity

    property var library: ({})
    property var client: null
    property var root: null

    function song(id, title, more) {
        return Object.assign({ publicId: id, title: title, artistName: null, albumName: null, albumId: "low-tide", length: 195, available: true }, more);
    }

    function album(id, title, more) {
        return Object.assign({ publicId: id, title: title, artists: [{ publicId: "lily", name: "Lily Broberg" }], year: 2022, coverImage: null }, more);
    }

    /** `count` things called "Aa 0", "Ab 1" and so on, in the order of their names. */
    function many(count, make) {
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
        return Array.from({ length: count }, (_, i) => make(i, letters[Math.floor(i * 26 / count)] + " " + i));
    }

    function init() {
        testCase.library = {
            albums: [testCase.album("low-tide", "Low Tide"), testCase.album("late-bloom", "Late Bloom", { artists: [{ name: "Buster Larsen" }] })],
            songs: many(3, (i, name) => song("song-" + i, name, { artistName: "Lily Broberg", albumName: "Low Tide" })),
            playlists: [{ publicId: "slowly", name: "Sunday, slowly", songCount: 1, coverImages: [] }],
            artists: [{ publicId: "lily", name: "Lily Broberg", coverImage: null }],
            genres: [{ publicId: "g2", name: "Techno", slug: "techno" }, { publicId: "g1", name: "Ambient", slug: "ambient" }],
            lovedAlbums: [], lovedArtists: [], lovedSongs: [], recent: [], notPlayed: [], refused: "",
            lowTide: [song("one", "Antenna Hill", { track: 4 }), song("two", "Breakwater", { artistName: "Sønder Allé", length: 3726 }),
                      song("gone", "Contour Lines", { available: false })]
        };
        testCase.failsFrom = Infinity;
        fake.requests = [];
        fake.hold = false;
        fake.held = [];
        device.reset();
        testCase.client = createTemporaryObject(clientComponent, testCase);
        tryCompare(testCase.client, "current", true);
    }

    function numbered(rows, query) {
        if ((query.page || 1) >= testCase.failsFrom) return fake.refusal(500, "The library is being repaired.");
        const first = ((query.page || 1) - 1) * query.limit;
        return fake.page(rows.slice(first, first + query.limit), { last_page: Math.max(1, Math.ceil(rows.length / query.limit)), total: rows.length });
    }

    FakeServer {
        id: fake

        function songs(query) {
            const wanted = testCase.library.songs.filter(song => !query.artistId || song.artistName === "Lily Broberg");
            const first = Number(query.cursor || 0), next = first + query.limit;
            if (1 + first / query.limit >= testCase.failsFrom) return fake.refusal(500, "The library is being repaired.");
            return fake.page(wanted.slice(first, next), { has_next_page: next < wanted.length, next_cursor: next < wanted.length ? "c" + next : null });
        }

        /** What the test wants to fail does. */
        function unlessRefused(path, answer) {
            return testCase.library.refused === path ? fake.refusal(500, "The library is being repaired.") : answer;
        }

        routes: ({
            "/api/albums/": query => fake.unlessRefused("albums", testCase.numbered(
                testCase.library.albums.filter(album => (!query.artistId || album.artists[0].publicId === query.artistId) && (!query.genre || album.genre === query.genre)), query)),
            "/api/albums/low-tide": () => fake.unlessRefused("album", testCase.album("low-tide", "Low Tide", { songs: testCase.library.lowTide })),
            "/api/albums/long": () => testCase.album("long", testCase.longName, {
                artists: [{ name: "Harmoniorkestret fra den Lille Havneby ved Fjorden og Dets Venner" }],
                songs: [testCase.song("one", testCase.longName, { artistName: testCase.longName })]
            }),
            "/api/artists/": query => testCase.numbered(testCase.library.artists, query),
            "/api/artists/lily": () => ({ publicId: "lily", name: "Lily Broberg", coverImage: null }),
            "/api/playlists/": query => fake.page(testCase.library.playlists, { total: testCase.library.playlists.length, limit: query.limit, offset: 0 }),
            "/api/playlists/slowly": () => ({
                publicId: "slowly", name: "Sunday, slowly", description: "For the kitchen", isSmart: false,
                coverImages: ["1", "2", "3", "4"].map(name => ({ url: "image://sized/" + name })),
                songs: testCase.many(200, (i, name) => testCase.song("song-" + i, name, { artistName: "Buster Larsen", coverImage: { url: "image://sized/song" + i } }))
            }),
            "/api/songs/": query => fake.unlessRefused("songs", fake.songs(Object.assign({}, query, { cursor: String(query.cursor || "0").replace("c", "") }))),
            "/api/genres/": () => testCase.library.genres,
            "/api/user/albums/loved": query => testCase.numbered(testCase.library.lovedAlbums, query),
            "/api/user/artists/loved": query => testCase.numbered(testCase.library.lovedArtists, query),
            "/api/user/songs/loved": query => testCase.numbered(testCase.library.lovedSongs, query),
            "/api/user/recent": () => testCase.library.recent,
            "/api/user/albums/not-played": () => testCase.library.notPlayed
        })
    }

    Component { id: clientComponent; ScriptedClient { server: fake } }

    /** The players, as far as the music pages use them. */
    QtObject {
        id: device
        property var queue: []
        property int currentIndex: 0
        property string sourceId: ""
        property string name: ""
        readonly property bool hasQueue: device.queue.length > 0
        readonly property bool playing: device.hasQueue
        readonly property var item: device.hasQueue ? {
            kind: "song", id: device.queue[device.currentIndex].publicId, title: device.queue[device.currentIndex].title,
            subtitle: device.queue[device.currentIndex].artistName, album: device.queue[device.currentIndex].albumName,
            playing: true, canSkip: true, canSeek: true, duration: 195
        } : {}

        function startPlaylist(sourceId, name, tracks, index) {
            device.currentIndex = index;
            device.sourceId = sourceId;
            device.name = name;
            device.queue = tracks;
            return true;
        }

        function reset() { device.startPlaylist("", "", [], 0); }
    }

    Component {
        id: rootComponent
        LibraryRoot {
            width: testCase.page.width
            height: testCase.page.height
            memberClient: testCase.client
            playbackQueue: device
            nowPlaying: device.item
            autoOpenMusic: false
            // As the shell opens it over whatever page there is.
            onNowPlayingRequested: navigationStack.push(playingComponent)
        }
    }

    Component {
        id: playingComponent
        NowPlayingPage { playbackQueue: device; nowPlaying: device.item }
    }

    /** Opens a page alone or, with `size`, on another canvas. */
    function open(show, size) {
        testCase.root = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, size ? { width: size.width, height: size.height } : {});
        show(testCase.root);
        const screen = testCase.root.currentScreen;
        waitForRendering(screen);
        return screen;
    }

    function openList(id) { return testCase.open(root => root.openList(id)); }
    function openItem(kind, id) { return testCase.open(root => root.openItem(kind, id, {})); }

    function press(key, times) {
        for (let i = 0; i < (times || 1); ++i) keyClick(key);
        wait(0);
    }

    function focused() { return testCase.Window.window.activeFocusItem; }

    /** The items with a ring, of which there is one as long as the page has the focus. */
    function rings(item) {
        const own = item.focusRing !== undefined && item.focusRing && item.focusRing.visible ? 1 : 0;
        return Array.from(item.children || []).reduce((sum, child) => sum + rings(child), own);
    }

    // Lists

    function test_a_grid_goes_on_after_the_first_part_and_keeps_the_focus() {
        testCase.library.albums = many(230, (i, name) => album("album-" + i, name));
        fake.hold = true;
        const screen = openList("albums");
        compare(screen.stateView.state, "loading");
        tryCompare(fake.held, "length", 1);
        fake.release();
        tryCompare(screen.grid, "count", 230);
        compare(fake.requests.map(request => request.query.page), [1, 2, 3]);
        compare(screen.grid.letters.length, 26);
        verify(screen.grid.tileAt(0).activeFocus);
        verify(screen.grid.tileAt(200) === null, "the rows far from the window do not exist");
    }

    function test_the_focus_stays_on_its_tile_while_more_albums_arrive() {
        testCase.library.albums = many(230, (i, name) => album("album-" + i, name));
        const screen = testCase.open(root => root.openList("albums"));
        tryVerify(() => screen.grid.count >= 100);
        fake.hold = true;
        press(Qt.Key_Right);
        press(Qt.Key_Down, 3);
        const index = screen.grid.currentIndex;
        const place = screen.grid.flickable.contentY;
        verify(index > 0 && place > 0);
        fake.release();
        tryCompare(screen.grid, "count", 230);
        compare(screen.grid.currentIndex, index);
        compare(screen.grid.flickable.contentY, place);
        verify(screen.grid.tileAt(index).activeFocus);
        press(Qt.Key_Left, index + 1);
        verify(screen.grid.letterStrip.activeFocus);
        press(Qt.Key_Down, 25);
        press(Qt.Key_Return);
        compare(screen.grid.tileAt(screen.grid.currentIndex).title.charAt(0), "Z");
    }

    function test_an_album_that_is_added_before_leaves_the_focus_on_its_own() {
        testCase.library.albums = many(50, (i, name) => album("album-" + i, name));
        const screen = openList("albums");
        tryCompare(screen.grid, "count", 50);
        screen.grid.focusIndex(7);
        const title = screen.grid.tileAt(7).title;
        testCase.library.albums = [album("new", "A 00")].concat(testCase.library.albums);
        testCase.client.change(["catalog"]);
        tryCompare(screen.grid, "count", 51, 5000);
        verify(screen.grid.tileAt(8).activeFocus);
        compare(screen.grid.tileAt(8).title, title);
        press(Qt.Key_Return);
        compare(testCase.root.currentScreen.publicId, "album-7");
    }

    function test_a_list_that_breaks_off_says_so_and_reads_on_data() {
        return [
            { tag: "albums, by a press", kind: "albums", presses: true },
            { tag: "albums, by itself", kind: "albums", presses: false },
            { tag: "songs, by a press", kind: "songs", presses: true },
            { tag: "songs, by itself", kind: "songs", presses: false }
        ];
    }

    function test_a_list_that_breaks_off_says_so_and_reads_on(data) {
        testCase.library[data.kind] = many(230, (i, name) => (data.kind === "songs" ? song : album)(data.kind + "-" + i, name));
        testCase.failsFrom = 2;
        const screen = openList(data.kind);
        const isGrid = data.kind === "albums";
        const list = isGrid ? screen.grid : screen.page.list, rest = isGrid ? screen.rest : screen.page.rest;
        tryCompare(list, "count", 100);
        tryVerify(() => isGrid || list.rowAt(0)?.activeFocus);
        if (isGrid) list.focusIndex(99);
        else list.focusRow(99);
        tryVerify(() => rest.visible);
        compare(rest.label.text, "This is not all of it. The library is being repaired.");
        const last = isGrid ? list.tileAt(99) : list.rowAt(99);
        tryVerify(() => last.mapToItem(screen, 0, last.height).y <= rest.y + (isGrid ? 0 : 1), 1000, "it does not lie over the list");

        // It stays, with the focus, while the core asks a server that still refuses.
        let changes = 0;
        rest.visibleChanged.connect(() => ++changes);
        if (data.presses) press(Qt.Key_Down);
        const asked = fake.requests.length;
        tryVerify(() => fake.requests.length >= asked + 4, 15000);
        wait(50);
        compare(changes, 0);
        compare(rest.button.activeFocus, data.presses);
        compare(rings(screen), 1);

        testCase.failsFrom = Infinity;
        if (data.presses) {
            press(Qt.Key_Up);
            verify(last.activeFocus);
            press(Qt.Key_Down);
            press(Qt.Key_Return);
        }
        tryVerify(() => list.count >= (isGrid ? 230 : 200), 20000);
        tryVerify(() => !rest.visible);
        tryVerify(() => (isGrid ? list.tileAt(99) : list.rowAt(99))?.activeFocus);
        compare(rings(screen), 1);
    }

    function test_the_other_lists_have_their_names_and_lead_to_their_pages_data() {
        return [
            { tag: "artists", kind: "artists", title: "Artists", first: "Lily Broberg", opens: "artist lily" },
            { tag: "playlists", kind: "playlists", title: "Playlists", first: "Sunday, slowly", opens: "playlist slowly" }
        ];
    }

    function test_the_other_lists_have_their_names_and_lead_to_their_pages(data) {
        const screen = openList(data.kind);
        tryCompare(screen.grid, "count", 1);
        compare(screen.grid.title, data.title);
        compare(screen.grid.tileAt(0).title, data.first);
        tryVerify(() => screen.grid.tileAt(0).activeFocus);
        press(Qt.Key_Return);
        const next = testCase.root.currentScreen;
        compare(next.kind + " " + next.publicId, data.opens);
        press(Qt.Key_Escape);
        compare(testCase.root.currentScreen, screen);
        verify(screen.grid.tileAt(0).activeFocus);
    }

    function test_songs_are_read_as_the_focus_comes_near_their_end() {
        testCase.library.songs = many(250, (i, name) => song("song-" + i, name, { artistName: "Buster Larsen" }));
        const screen = openList("songs");
        const list = screen.page.list;
        tryCompare(list, "count", 100);
        tryVerify(() => list.rowAt(0) !== null && list.rowAt(0).activeFocus);
        compare(list.rowAt(0).subtitle, "Buster Larsen");
        compare(list.rowAt(0).time, "3:15");
        press(Qt.Key_Down, 60);
        compare(fake.reads("/api/songs/"), 1);
        press(Qt.Key_Down, 15);
        tryCompare(list, "count", 200);
        verify(list.rowAt(75).activeFocus);
        compare(rings(screen), 1);
        verify(list.rowAt(0) === null, "the rows far from the window do not exist");

        press(Qt.Key_Return);
        tryCompare(device, "sourceId", "songs");
        compare(device.queue.length, 200);
        compare(device.currentIndex, 75);
        compare(testCase.root.currentScreen.objectName, "nowPlayingScreen");
        press(Qt.Key_Escape);
        verify(list.rowAt(75).activeFocus);
        verify(list.rowAt(75).playing);
        compare(list.rowAt(75).Accessible.description, "Playing");
    }

    function test_a_genre_leads_to_its_albums() {
        testCase.library.albums = [album("low-tide", "Low Tide", { genre: "ambient" }), album("other", "Other", { genre: "techno" })];
        const genres = openList("genres");
        tryVerify(() => genres.page.list.rowAt(1) !== null);
        compare(genres.page.list.rowAt(0).title, "Ambient");
        tryVerify(() => genres.page.list.rowAt(0).activeFocus);
        press(Qt.Key_Return);
        const albums = testCase.root.currentScreen;
        compare(albums.title, "Ambient");
        tryCompare(albums.grid, "count", 1);
        compare(albums.grid.tileAt(0).title, "Low Tide");
        compare(albums.grid.tileAt(0).subtitle, "Lily Broberg");
    }

    function test_favorites_have_rows_above_their_songs() {
        testCase.library.lovedAlbums = many(60, (i, name) => album("album-" + i, name));
        testCase.library.lovedArtists = testCase.library.artists;
        testCase.library.lovedSongs = testCase.library.songs;
        const screen = openList("favorites");
        const page = screen.page;
        tryCompare(page, "isEmpty", false);
        tryVerify(() => page.rowAt(0) && page.rowAt(0).count === 60, 5000, "a row has all of them, also after the first part");
        compare([0, 1].map(i => page.rowAt(i).title), ["Albums", "Artists"]);
        tryVerify(() => page.rowAt(0).tileAt(0).activeFocus);
        press(Qt.Key_Down);
        verify(page.rowAt(1).tileAt(0).activeFocus);
        press(Qt.Key_Down);
        verify(page.list.rowAt(0).activeFocus);
        verifyWhole(screen, focused());
        press(Qt.Key_Up);
        verify(page.rowAt(1).tileAt(0).activeFocus);
        verifyWhole(screen, focused());
        press(Qt.Key_Up);
        verifyWhole(screen, focused());

        press(Qt.Key_Down, 3);
        press(Qt.Key_Return);
        tryCompare(device, "name", "Favorite songs");
        compare(device.currentIndex, 1);
    }

    function test_favorites_of_one_kind_leave_no_gap() {
        testCase.library.lovedSongs = testCase.library.songs;
        const screen = openList("favorites");
        tryCompare(screen.page.list, "count", 3);
        compare(screen.page.rows.length, 0);
        tryVerify(() => screen.page.list.rowAt(0) !== null && screen.page.list.rowAt(0).activeFocus);
        verifyWhole(screen, screen.page.titleText.visible ? focused() : null);
    }

    function test_an_empty_list_says_so_and_can_be_asked_again_data() {
        return [
            { tag: "albums", list: "albums", part: "albums", heading: "There are no albums yet" },
            { tag: "songs", list: "songs", part: "songs", heading: "There are no songs yet" },
            { tag: "playlists", list: "playlists", part: "playlists", heading: "You have no playlists yet" },
            { tag: "genres", list: "genres", part: "genres", heading: "There are no genres yet" },
            { tag: "favorites", list: "favorites", part: "", heading: "You have no favorites yet" }
        ];
    }

    function test_an_empty_list_says_so_and_can_be_asked_again(data) {
        if (data.part) testCase.library[data.part] = [];
        const screen = openList(data.list);
        tryCompare(screen.stateView, "state", "emptyHome");
        compare(screen.stateView.headingText.text, data.heading);
        tryVerify(() => screen.stateView.retryButton.activeFocus);
        compare(rings(screen), 1);
    }

    function test_what_cannot_be_read_says_why_and_is_read_again_data() {
        return [
            { tag: "albums", refused: "albums", open: root => root.openList("albums") },
            { tag: "songs", refused: "songs", open: root => root.openList("songs") },
            { tag: "album", refused: "album", open: root => root.openItem("album", "low-tide", {}) },
            { tag: "songs of an artist", refused: "songs", open: root => root.openItem("artist", "lily", {}) }
        ];
    }

    function test_what_cannot_be_read_says_why_and_is_read_again(data) {
        testCase.library.refused = data.refused;
        const screen = testCase.open(data.open);
        tryCompare(screen.stateView, "state", "rowError");
        compare(screen.stateView.messageText.text, "The library is being repaired.");
        tryVerify(() => screen.stateView.retryButton.activeFocus);
        testCase.library.refused = "";
        press(Qt.Key_Return);
        tryCompare(screen, "ready", true);
        tryVerify(() => rings(screen) === 1 && !screen.stateView.activeFocus);
    }

    // The pages of an album, an artist and a playlist

    function test_an_album_has_its_facts_at_the_left_and_its_songs_at_the_right() {
        const screen = openItem("album", "low-tide");
        tryCompare(screen, "ready", true);
        compare(screen.titleText.text, "Low Tide");
        compare(findChild(screen, "detailArtist").text, "Lily Broberg");
        compare(screen.factsText.text, "2022 · 3 songs · 1h 9m");
        tryVerify(() => screen.playButton.activeFocus);
        const list = screen.music.list;
        tryVerify(() => list.rowAt(2) !== null);
        const rows = [0, 1, 2].map(i => list.rowAt(i));
        compare(rows.map(row => row.number), ["4", "2", "3"]);
        compare(rows.map(row => row.time), ["3:15", "1:02:06", "3:15"]);
        compare(rows.map(row => row.subtitle), ["", "Sønder Allé", ""]);
        verify(!rows[0].cover.visible, "its cover stands at the left");
        compare(rows[2].Accessible.description, "Not available");
        verify(screen.picture.x + screen.picture.width < list.rowAt(0).mapToItem(screen, 0, 0).x);

        press(Qt.Key_Right);
        verify(screen.shuffleButton.activeFocus);
        press(Qt.Key_Right);
        verify(list.hasFocus);
        press(Qt.Key_Left);
        verify(screen.shuffleButton.activeFocus);
        press(Qt.Key_Left);
        verify(screen.playButton.activeFocus);
        compare(rings(screen), 1);
    }

    function test_an_album_plays_with_its_artist_and_its_name() {
        openItem("album", "low-tide");
        const screen = testCase.root.currentScreen;
        tryVerify(() => screen.playButton.activeFocus);
        press(Qt.Key_Return);
        tryCompare(device, "sourceId", "low-tide");
        compare(device.name, "Low Tide");
        compare(device.queue.map(track => track.title), ["Antenna Hill", "Breakwater"], "without the one that is gone");
        compare(device.queue.map(track => track.artistName), ["Lily Broberg", "Sønder Allé"]);
        compare(device.queue.map(track => track.albumName), ["Low Tide", "Low Tide"]);
        compare(device.queue[0].lengthText, "3:15");
        compare(testCase.root.currentScreen.objectName, "nowPlayingScreen");
        compare(testCase.root.currentScreen.screen.artistText.text, "Lily Broberg");
        compare(testCase.root.currentScreen.screen.albumText.text, "Low Tide");
        press(Qt.Key_Backspace);
        compare(testCase.root.currentScreen, screen);
        verify(screen.playButton.activeFocus);
        verify(screen.music.list.rowAt(0).playing);
    }

    function test_a_song_that_is_gone_says_why_it_does_not_play() {
        const screen = openItem("album", "low-tide");
        tryVerify(() => screen.playButton.activeFocus);
        press(Qt.Key_Right, 2);
        press(Qt.Key_Down, 3);
        compare(screen.music.list.currentIndex, 2);
        press(Qt.Key_Return);
        tryCompare(testCase.root.notice, "visible", true);
        compare(testCase.root.noticeText.text, "This song is unavailable.");
        compare(device.queue.length, 0);
        compare(testCase.root.currentScreen, screen);
        verify(screen.music.list.rowAt(2).activeFocus);
        tryCompare(testCase.root.notice, "visible", false, 6000);
    }

    function test_an_album_without_songs_can_be_asked_again() {
        testCase.library.lowTide = [];
        const screen = openItem("album", "low-tide");
        tryCompare(screen, "ready", true);
        verify(!screen.playButton.visible && screen.emptyState.visible);
        compare(screen.emptyState.headingText.text, "This album has no songs");
        tryVerify(() => screen.emptyState.retryButton.activeFocus);
        compare(rings(screen), 1);
        testCase.library.lowTide = [song("one", "Antenna Hill")];
        press(Qt.Key_Return);
        tryVerify(() => screen.playButton.activeFocus);
        compare(rings(screen), 1);
    }

    function test_a_playlist_has_the_covers_of_its_songs() {
        const screen = openItem("playlist", "slowly");
        tryCompare(screen, "ready", true);
        compare(screen.titleText.text, "Sunday, slowly");
        compare(screen.factsText.text, "For the kitchen · 200 songs · 10h 50m");
        compare(screen.picture.quarters.count, 4);
        const list = screen.music.list;
        tryVerify(() => list.rowAt(0) !== null);
        verify(list.rowAt(0).cover.visible);
        tryCompare(list.rowAt(0).cover.image, "status", Image.Ready);
        compare(list.rowAt(0).subtitle, "Buster Larsen");
        const made = Array.from({ length: 200 }, (_, i) => list.rowAt(i)).filter(row => row !== null).length;
        verify(made <= 16, made + " of 200 songs load their cover");
    }

    function test_shuffle_plays_all_of_it_in_another_order() {
        const screen = openItem("playlist", "slowly");
        tryVerify(() => screen.playButton.activeFocus);
        press(Qt.Key_Right);
        press(Qt.Key_Return);
        tryCompare(device, "sourceId", "slowly");
        compare(device.queue.length, 200);
        const order = device.queue.map(track => track.publicId);
        compare(new Set(order).size, 200);
        verify(order.join() !== Array.from(order).sort((a, b) => Number(a.slice(5)) - Number(b.slice(5))).join());
    }

    function test_an_artist_plays_every_song_and_not_only_those_of_the_page() {
        testCase.library.songs = many(130, (i, name) => song("song-" + i, name, { artistName: "Lily Broberg" }));
        const screen = openItem("artist", "lily");
        tryVerify(() => screen.playButton.activeFocus);
        compare(screen.factsText.text, "1 album");
        press(Qt.Key_Return);
        tryCompare(device, "sourceId", "lily");
        compare(device.queue.length, 130);
    }

    /** The focused control with its ring is on the page, and nothing that is seen cuts it. */
    function verifyWhole(page, item) {
        verify(item && item.activeFocus, "the focus is where it is expected");
        tryVerify(() => {
            const ring = item.focusRing.mapToItem(page, 0, 0, item.focusRing.width, item.focusRing.height);
            for (let above = item; above !== page; above = above.parent) {
                if (above.opacity !== 1 || !above.visible) return false;
                if (!above.clip) continue;
                const window = above.mapToItem(page, 0, 0, above.width, above.height);
                if (ring.y < window.y - 0.5 || ring.y + ring.height > window.y + window.height + 0.5) return false;
            }
            return ring.y + ring.height <= page.height + 14 && ring.y >= -Theme.space.md;
        }, 1000, String(item) + " is seen whole");
    }

    function test_the_page_of_an_artist_scrolls_as_one_data() {
        return [{ tag: "16:9", width: 1412, height: 972 }, { tag: "64:27", width: 2052, height: 972 }, { tag: "4:3", width: 932, height: 972 }];
    }

    function test_the_page_of_an_artist_scrolls_as_one(data) {
        testCase.library.albums = many(8, (i, name) => album("album-" + i, name));
        testCase.library.songs = many(30, (i, name) => song("song-" + i, name, { artistName: "Lily Broberg" }));
        const screen = testCase.open(root => root.openItem("artist", "lily", {}), data);
        const music = screen.music;
        tryVerify(() => screen.playButton.activeFocus);
        verifyWhole(screen, screen.playButton);
        press(Qt.Key_Right);
        verifyWhole(screen, screen.shuffleButton);
        press(Qt.Key_Right);
        verify(music.activeFocus);
        press(Qt.Key_Up, 3);
        verifyWhole(screen, music.rowAt(0).tileAt(0));
        press(Qt.Key_Right);
        verifyWhole(screen, music.rowAt(0).tileAt(1));
        for (let i = 0; i < 12; ++i) {
            press(Qt.Key_Down);
            verifyWhole(screen, music.list.rowAt(i));
        }
        verify(music.list.height >= 7 * music.list.step, "most of the page is there for the songs");
        press(Qt.Key_Up, 12);
        verifyWhole(screen, music.rowAt(0).tileAt(1));
    }

    function test_an_album_opens_from_its_artist_and_back_leads_to_its_tile() {
        testCase.library.albums = many(8, (i, name) => album(i === 6 ? "low-tide" : "album-" + i, name));
        const artist = openItem("artist", "lily");
        tryVerify(() => artist.playButton.activeFocus);
        press(Qt.Key_Right, 2);
        press(Qt.Key_Up);
        press(Qt.Key_Right, 6);
        const row = artist.music.rowAt(0);
        verify(row.tileAt(6).activeFocus);
        const place = row.flickable.contentX;
        verify(place > 0);
        press(Qt.Key_Return);
        const opened = testCase.root.currentScreen;
        verify(opened !== artist);
        tryVerify(() => opened.playButton.activeFocus);
        compare(opened.titleText.text, "Low Tide");
        press(Qt.Key_Escape);
        compare(testCase.root.currentScreen, artist);
        verify(row.tileAt(6).activeFocus);
        compare(row.flickable.contentX, place);
        compare(rings(testCase.root), 1);
    }

    function test_very_long_names_leave_the_buttons_on_the_page() {
        const screen = openItem("album", "long");
        tryVerify(() => screen.playButton.activeFocus);
        verifyWhole(screen, screen.playButton);
        verify(screen.titleText.truncated);
        compare(screen.titleText.Accessible.name, longName);
        tryVerify(() => screen.music.list.rowAt(0) !== null);
        const row = screen.music.list.rowAt(0);
        verify(row.titleText.truncated && row.subtitleText.truncated);
        verify(row.titleText.mapToItem(row, row.titleText.width, 0).x < row.timeText.x);
    }

    function test_a_change_on_the_server_keeps_the_focus() {
        const screen = openItem("album", "low-tide");
        tryVerify(() => screen.playButton.activeFocus);
        press(Qt.Key_Right, 2);
        press(Qt.Key_Down, 3);
        compare(screen.music.list.currentIndex, 2);
        testCase.library.lowTide = [song("one", "Antenna Hill")];
        testCase.client.change(["catalog"]);
        tryCompare(screen.music.list, "count", 1, 5000);
        tryVerify(() => screen.music.list.rowAt(0).activeFocus);
        testCase.library.lowTide = [];
        testCase.client.change(["catalog"]);
        tryCompare(screen.music.list, "count", 0, 5000);
        tryVerify(() => screen.emptyState.retryButton.activeFocus);
        compare(rings(screen), 1);
    }

    // The start page

    function test_the_start_page_has_what_there_is_and_the_ways_to_all_of_it() {
        testCase.library.recent = [
            { publicId: "r1", albumPublicId: "low-tide", albumTitle: "Low Tide", songPublicId: "one", songTitle: "Antenna Hill", artistName: "Lily Broberg", coverImage: null },
            { publicId: "r3", albumPublicId: "low-tide", albumTitle: "Low Tide", songPublicId: "two", songTitle: "Breakwater", artistName: "Lily Broberg", coverImage: null },
            { publicId: "r2", songPublicId: "loose", songTitle: "Loose End", artistName: "Buster Larsen", coverImage: null },
            // Of a library that the member has lost.
            { publicId: "r4", songPublicId: null, songTitle: null, albumPublicId: null, albumTitle: null, artistName: null, coverImage: null }
        ];
        const screen = testCase.open(root => root.openMusic());
        tryVerify(() => screen.page.rows.length === 3);
        compare(screen.page.rows.map(row => row.title), ["Recently played", "Recently added", "Playlists"]);
        const played = screen.page.rowAt(0);
        compare(played.count, 2, "an album stands there once, however many of its songs were played");
        compare(played.tileAt(0).title, "Low Tide");
        tryVerify(() => played.tileAt(0).activeFocus);
        compare(rings(screen), 1);

        press(Qt.Key_Right);
        press(Qt.Key_Return);
        tryCompare(device, "queue", device.queue);
        tryVerify(() => device.queue.length === 1);
        compare(device.queue[0].title, "Loose End");
        compare(device.queue[0].artistName, "Buster Larsen");
        press(Qt.Key_Escape);

        const pages = { albums: "catalogGridScreen", artists: "catalogGridScreen", songs: "songsScreen", playlists: "catalogGridScreen",
                        genres: "genresScreen", favorites: "favoritesScreen" };
        compare(screen.page.ways.map(way => way.label), ["Albums", "Artists", "Songs", "Playlists", "Genres", "Favorites"]);
        for (const id in pages) {
            screen.page.wayOpened(id);
            compare(testCase.root.currentScreen.objectName, pages[id]);
            press(Qt.Key_Escape);
            compare(testCase.root.currentScreen, screen);
        }
    }

    function test_the_rail_opens_its_pages_anew() {
        openItem("album", "low-tide");
        const root = testCase.root;
        root.openList("songs");
        compare(root.navigationStack.depth, 2);
        verify(root.handleRailEntry("music"));
        compare(root.currentScreen.objectName, "musicHomeScreen");
        verify(root.handleRailEntry("search"));
        compare(root.navigationStack.depth, 1);
        let left = 0;
        root.navigationStack.backAtRoot.connect(() => ++left);
        press(Qt.Key_Escape);
        compare(left, 1);
    }

    function test_the_start_page_without_music_says_so() {
        for (const part of ["albums", "playlists"]) testCase.library[part] = [];
        const screen = testCase.open(root => root.openMusic());
        tryCompare(screen.page.stateView, "state", "emptyHome");
        compare(screen.page.stateView.headingText.text, "There is no music here yet");
        tryVerify(() => screen.page.stateView.retryButton.activeFocus);
        testCase.library.albums = [album("low-tide", "Low Tide")];
        press(Qt.Key_Return);
        tryVerify(() => screen.page.rows.length === 1);
        tryVerify(() => screen.page.rowAt(0).tileAt(0).activeFocus);
    }

    /** The page's first text or picture from the left. */
    function test_every_page_begins_at_the_same_place() {
        testCase.library.lovedAlbums = testCase.library.albums;
        const leftOf = (item, page) => item.mapToItem(page, 0, 0).x;
        const grid = openList("albums");
        compare(leftOf(grid.grid.children.find(child => child.text === "Albums"), grid), Theme.space.md);
        const songs = openList("songs");
        tryVerify(() => songs.page.list.rowAt(0) !== null);
        compare(leftOf(songs.page.titleText, songs), Theme.space.md);
        compare(leftOf(songs.page.list.rowAt(0).cover, songs), Theme.space.md);
        const detail = openItem("album", "low-tide");
        tryCompare(detail, "ready", true);
        compare(leftOf(detail.picture, detail), Theme.space.md);
    }
}
