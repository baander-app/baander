import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** Back, Forward and a data reload keep a page's scroll position and focused card. */
TestCase {
    id: testCase
    name: "DesktopPagePosition"
    when: windowShown
    width: 1280
    height: 800

    Component {
        id: apiComponent
        QtObject {
            property var requests: []
            property var responder: null
            /** While true, answers wait in `held` until `release()`. */
            property bool holding: false
            property var held: []
            function dispatch(method, path, body, query, callback) {
                requests = requests.concat([{ method: method, path: path, body: body, query: query }]);
                const answer = function() { callback(responder(method, path, body, query)); };
                if (holding) held = held.concat([answer]);
                else answer();
            }
            function release() {
                const waiting = held;
                held = [];
                holding = false;
                for (let i = 0; i < waiting.length; ++i) {
                    // A page that is gone by now fails in its callback, which the native bridge ignores too.
                    try { waiting[i](); } catch (error) { console.debug(error); }
                }
            }
            function get(path, callback) { dispatch("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { dispatch("GET", path, {}, query, callback); }
            function put(path, body, callback) { dispatch("PUT", path, body, {}, callback); }
            function remove(path, body, callback) { dispatch("DELETE", path, body, {}, callback); }
        }
    }

    Component {
        id: shellComponent
        Item {
            id: shell
            width: 1280
            height: 800
            property var api: null
            readonly property alias client: scripted
            property alias router: routerItem
            property alias routeView: routeViewItem
            property alias outsideField: outsideFieldItem
            property QtObject player: QtObject { property bool playerOpen: false }

            ScriptedClient {
                id: scripted
                server: shell.api
                connects: false
            }

            DesktopRouter { id: routerItem }

            DesktopRouteView {
                id: routeViewItem
                anchors.fill: parent
                router: routerItem
                controller: shell.player
                onScreenLoaded: function(screen) {
                    if (screen.client !== undefined) screen.client = shell.client;
                    if (typeof screen.load === "function") screen.load();
                }
            }

            TextInput { id: outsideFieldItem }
        }
    }

    Component {
        id: playerComponent
        QtObject {
            property bool playerOpen: false
            property QtObject musicEngine: null
            property QtObject playbackQueue: QtObject {
                property int started: 0
                function startPlaylist(id, name, tracks, index) { started += 1; return true; }
            }
        }
    }

    Component { id: memberComponent; QtObject { property string publicId: "viewer" } }

    property int reads: 0

    function ok(data, meta) {
        return { ok: true, status: 200, data: { data: data, meta: meta || {} }, error: "" };
    }

    function movies(count) {
        const list = [];
        for (let i = 0; i < count; ++i) {
            list.push({ publicId: "movie-" + i, title: "Movie " + i, year: 2020, videos: [], watched: false });
        }
        return list;
    }

    function viewing(kind, from, count) {
        const list = [];
        for (let i = from; i < from + count; ++i) {
            list.push({ titleKind: kind, titleId: kind + "-" + i, videoId: "video-" + i, title: "Title " + i,
                        seasonNumber: null, episodeNumber: null, positionSeconds: 60 });
        }
        return list;
    }

    function groups(count) {
        const list = [];
        for (let i = 0; i < count; ++i) {
            list.push({ publicId: "collection-" + i, collectionId: i, name: "Collection " + i, count: 2 });
        }
        return list;
    }

    function genres(count) {
        const list = [];
        for (let i = 0; i < count; ++i) list.push({ slug: "genre-" + i, name: "Genre " + i, count: 2 });
        return list;
    }

    function answer(method, path, body, query) {
        if (path === "/api/movies/" || path === "/api/user/movies/loved") return ok(movies(60), { last_page: 1 });
        if (path === "/api/movies/discovery") {
            return ok({ featured: null, recentlyAdded: movies(12), genres: genres(8), franchises: groups(4) });
        }
        if (path === "/api/user/movies/recent") return ok(movies(12));
        if (path === "/api/user/continue-watching" || path === "/api/user/up-next") {
            const kind = path === "/api/user/up-next" ? "episode" : query.kind;
            const offset = Number(query.offset);
            return ok({ items: viewing(kind, offset, 20), nextOffset: offset < 40 ? offset + 20 : null });
        }
        if (path === "/api/tv/series") {
            const series = [];
            for (let i = 0; i < 40; ++i) series.push({ publicId: "series-" + i, name: "Series " + i, seasons: [] });
            return ok(series, { last_page: 1 });
        }
        if (path === "/api/movies/search") {
            return ok({ movies: movies(20), people: [], franchises: groups(4), collections: groups(4) });
        }
        if (path === "/api/user/movies/loved/state") return ok({});
        if (path === "/api/albums/" && query.sort === "year") {
            const albums = [];
            for (let i = 0; i < 400; ++i) albums.push({ publicId: "album-" + i, title: "Album " + i, year: 1980 + Math.floor(i / 10) });
            return ok(albums, { current_page: 1, last_page: 1 });
        }
        if (path.startsWith("/api/albums/album-")) {
            return ok({ publicId: path.slice(12), title: "Album", songs: [{ publicId: "song-1", title: "Song 1", available: true }] });
        }
        if (path === "/api/genres/") {
            const list = [];
            // The key of the sixth comes once more.
            for (let i = 0; i < 600; ++i) list.push({ slug: "genre-" + (i === 300 ? 5 : i), name: "Genre " + String(i).padStart(3, "0") });
            return ok(list, { last_page: 1 });
        }
        if (path === "/api/playlists/long" || path === "/api/playlists/empty") {
            const songs = [];
            for (let i = 0; path === "/api/playlists/long" && i < 400; ++i) songs.push({ publicId: "song-" + i, title: "Song " + i, available: true });
            return ok({ publicId: path.slice(15), name: "List", songs: songs, isOwned: true, ownerPublicId: "viewer" });
        }
        if (path === "/api/albums/" || path === "/api/artists/" || path === "/api/songs/") {
            const items = [];
            for (let i = 0; i < 20; ++i) items.push({ publicId: "music-" + i, title: "Item " + i, name: "Item " + i });
            return ok(items);
        }
        if (path === "/api/people") {
            const people = [];
            for (let i = 0; i < 60; ++i) people.push({ publicId: "person-" + i, name: "Person " + i, movieCount: 1 });
            return ok(people, { last_page: 1 });
        }
        if (path === "/api/tv/series/series-1") {
            return ok({ publicId: "series-1", name: "Series 1", unseasonedCount: 0,
                        seasons: [{ publicId: "season-1", number: 1, ownedCount: 30, totalCount: 30 },
                                  { publicId: "season-2", number: 2, ownedCount: 60, totalCount: 60 }] });
        }
        if (path === "/api/tv/series/series-1/episodes") {
            const episodes = [];
            for (let i = 0; i < 30; ++i) {
                // Every read brings a new position, as watching between two reads does.
                episodes.push({ publicId: "episode-" + i, name: "Episode " + i, watched: false,
                                videos: [{ publicId: "video-" + i, positionSeconds: ++reads }] });
            }
            return ok(episodes, { last_page: query.season === "season-2" ? 2 : 1 });
        }
        if (path === "/api/people/person-1") return ok({ publicId: "person-1", name: "Person 1", movieCount: 60 });
        if (path === "/api/people/person-1/credits") {
            return ok(movies(60).map(function(movie) { return Object.assign({ kind: "movie", roles: [] }, movie); }),
                      { last_page: 1 });
        }
        if (path === "/api/movies/collections" || path === "/api/movies/franchises") {
            return ok(groups(query.limit), { last_page: 1 });
        }
        if (path === "/api/movies/genres") return ok(genres(60), { last_page: 1 });
        if (path === "/api/movies/movie-2") return ok(movies(3)[2]);
        if (path === "/api/movies/movie-2/credits") {
            const credits = [];
            for (let i = 0; i < 50; ++i) {
                credits.push({ publicId: "credit-" + i, personPublicId: "person-" + i, name: "Person " + i,
                               role: { job: "Actor" } });
            }
            return ok(credits, { last_page: 1 });
        }
        if (method === "PUT") return ok({ watched: body.watched });
        return ok([]);
    }

    function makeShell(route) {
        const api = createTemporaryObject(apiComponent, testCase, { responder: testCase.answer });
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, { api: api });
        // The first page loads one event later; navigating before that would load the new page twice.
        tryVerify(function() { return shell.routeView.currentScreen !== null; });
        shell.router.navigate(route);
        tryVerify(function() { return shell.routeView.currentScreen !== null; });
        return shell;
    }

    /** The page's scroll area: its flickable sits below the item that carries `flickableItem`. */
    function scrollArea(item) {
        if (item.flickableItem) return item;
        for (let i = 0; i < item.children.length; ++i) {
            const found = scrollArea(item.children[i]);
            if (found) return found;
        }
        return null;
    }

    function flickable(shell) { return scrollArea(shell.routeView.currentScreen).flickableItem; }

    function find(item, key) {
        if (!item.visible) return null;
        if (item.positionKey === key) return item;
        for (let i = 0; i < item.children.length; ++i) {
            const found = find(item.children[i], key);
            if (found) return found;
        }
        return null;
    }

    function card(shell, key) { return find(flickable(shell).contentItem, key); }

    /** Scrolls the card into view, focuses it and returns the scroll position. */
    function focusCard(shell, key) {
        tryVerify(function() { return card(shell, key) !== null; });
        const item = card(shell, key);
        const view = flickable(shell);
        tryVerify(function() { return view.contentHeight > view.height && item.width > 0; });
        waitForRendering(shell);
        view.contentY = Math.min(view.contentHeight - view.height,
                                 item.mapToItem(view.contentItem, 0, 0).y - 100);
        verify(view.contentY > 0, "the page scrolls");
        item.forceActiveFocus();
        return view.contentY;
    }

    function verifyRestored(shell, key, y) {
        tryVerify(function() { return flickable(shell).contentY === y; }, 2000, "scroll position restored");
        tryVerify(function() { return card(shell, key) !== null && card(shell, key).activeFocus; }, 2000, "focused card restored");
    }

    function test_back_and_forward_restore_the_page_data() {
        return [
            { tag: "movie browser", route: "/movies/browse", key: "movie-40" },
            { tag: "movie browser list", route: "/movies/browse?view=list", key: "movie-40" },
            { tag: "favorite movies", route: "/movies/favorites", key: "movie-40" },
            { tag: "movies home", route: "/movies", key: "recentlyWatched:movie-3" },
            { tag: "TV", route: "/tv", key: "series-30" },
            { tag: "series", route: "/tv/series/series-1", key: "episode-20" },
            { tag: "people", route: "/people", key: "person-40" },
            { tag: "person", route: "/people/person-1", key: "movie-40" },
            { tag: "search", route: "/search?q=item&scope=all", key: "song:music-12" },
            { tag: "search franchise", route: "/search?q=item&scope=all", key: "franchise:2" },
            { tag: "genre", route: "/movies/genres", key: "genre-50" },
            { tag: "home genre", route: "/movies", key: "genre:genre-5" },
            { tag: "home franchise", route: "/movies", key: "franchise:2" },
            { tag: "home collection", route: "/movies", key: "collection:collection-2" },
            { tag: "collection", route: "/movies/collections", key: "collection:collection-20" },
            { tag: "franchise", route: "/movies/collections", key: "franchise:20" },
            { tag: "credit", route: "/movies/movie-2", key: "credit-40" }
        ];
    }

    function test_back_and_forward_restore_the_page(row) {
        const shell = makeShell(row.route);
        const y = focusCard(shell, row.key);
        shell.router.navigate("/movies/movie-1");
        tryCompare(shell.routeView.currentMatch, "name", "movies.movie");
        verify(shell.router.back());
        verifyRestored(shell, row.key, y);

        verify(shell.router.back());
        verify(shell.router.forward());
        verifyRestored(shell, row.key, y);
    }

    function test_a_long_page_makes_only_the_cards_near_the_view_data() {
        // The timeline shows the newest year first.
        return [
            { tag: "timeline", route: "/music/browse?view=timeline", last: "album-9" },
            { tag: "playlist", route: "/music/playlists/long", last: "song-399" }
        ];
    }

    function test_a_long_page_makes_only_the_cards_near_the_view(row) {
        const shell = makeShell(row.route);
        const view = () => flickable(shell);
        const made = function() {
            const cards = [];
            const collect = function(item) {
                if (item.positionKey) cards.push(item);
                else for (let i = 0; i < item.children.length; ++i) collect(item.children[i]);
            };
            collect(view().contentItem);
            return cards;
        };
        tryVerify(() => view().contentHeight > 5 * view().height && made().length > 0);
        waitForRendering(shell);
        verify(made().length < 200, made().length + " cards");
        view().contentY = Math.round(view().contentHeight / 2);
        waitForRendering(shell);
        const item = made().find(card => card.mapToItem(view(), 0, 0).y > 100);
        const key = item.positionKey;
        const y = view().contentY;
        item.forceActiveFocus();
        shell.router.navigate("/movies/movie-1");
        verify(shell.router.back());
        verifyRestored(shell, key, y);

        // The focused card keeps the focus out of sight.
        view().contentY = 0;
        waitForRendering(shell);
        verify(card(shell, key).activeFocus);
        verify(made().length < 200, made().length + " cards");
        keyClick(Qt.Key_End);
        tryVerify(() => card(shell, row.last) !== null && card(shell, row.last).activeFocus);
        verify(card(shell, row.last).mapToItem(view(), 0, 0).y < view().height, "it is in sight");
    }

    /** The key of the card that has the focus. */
    function focusedKey(shell) {
        let item = shell.Window.activeFocusItem;
        while (item && !item.positionKey) item = item.parent;
        return item ? item.positionKey : "";
    }

    /** Opens a long page, focuses the card `key` and scrolls it out of sight. */
    function leaveCard(route, key) {
        const shell = makeShell(route);
        tryVerify(() => flickable(shell).contentHeight > 5 * flickable(shell).height && card(shell, key) !== null);
        waitForRendering(shell);
        card(shell, key).forceActiveFocus();
        flickable(shell).contentY = Math.round(flickable(shell).contentHeight / 2);
        waitForRendering(shell);
        return shell;
    }

    function test_the_arrow_keys_start_from_the_focused_card_out_of_sight_data() {
        return [Qt.Key_Down, Qt.Key_Right, Qt.Key_Up, Qt.Key_Left].map(key => ({ tag: String(key), key: key }));
    }

    function test_the_arrow_keys_start_from_the_focused_card_out_of_sight(row) {
        const shell = leaveCard("/music/genres", "genre-22");
        const view = flickable(shell);
        const away = view.contentY;
        view.contentY = 0;
        waitForRendering(shell);
        keyClick(row.key);
        const next = focusedKey(shell);
        verify(next !== "genre-22");

        card(shell, "genre-22").forceActiveFocus();
        view.contentY = away;
        waitForRendering(shell);
        keyClick(row.key);
        compare(focusedKey(shell), next);
        const y = card(shell, next).mapToItem(view, 0, 0).y;
        verify(y > -1 && y < view.height, "it is in sight");
    }

    function test_back_restores_a_focused_card_out_of_sight_data() {
        return [
            { tag: "genres", route: "/music/genres", key: "genre-20" },
            { tag: "timeline", route: "/music/browse?view=timeline", key: "album-395" },
            { tag: "playlist", route: "/music/playlists/long", key: "song-3" }
        ];
    }

    function test_back_restores_a_focused_card_out_of_sight(row) {
        const shell = leaveCard(row.route, row.key);
        compare(focusedKey(shell), row.key);
        const y = flickable(shell).contentY;
        shell.router.navigate("/movies/movie-1");
        verify(shell.router.back());
        verifyRestored(shell, row.key, y);
    }

    function test_two_items_of_one_key_keep_their_own_focus() {
        const shell = makeShell("/music/genres");
        const view = flickable(shell);
        tryVerify(() => view.contentHeight > 5 * view.height && card(shell, "genre-0") !== null);
        waitForRendering(shell);
        view.contentY = card(shell, "genre-0").parent.height / 2 - 200;
        waitForRendering(shell);
        const second = card(shell, "genre-5");
        compare(second.Accessible.name, "Genre 300");
        second.forceActiveFocus();
        view.contentY = 0;
        waitForRendering(shell);
        compare(shell.Window.activeFocusItem.Accessible.name, "Genre 300");
    }

    function test_the_open_menu_and_dialog_of_a_card_stay_when_it_goes_out_of_sight() {
        const shell = makeShell("/music/browse?view=timeline");
        const view = flickable(shell);
        tryVerify(() => view.contentHeight > 5 * view.height && card(shell, "album-395") !== null);
        waitForRendering(shell);
        const item = card(shell, "album-395");
        mouseClick(item, 40, 40, Qt.RightButton);
        const menu = item.contextMenu.item;
        tryVerify(() => menu.menu.opened);
        view.contentY = view.contentHeight / 2;
        waitForRendering(shell);
        verify(menu.menu.opened);
        menu.menu.close();
        menu.trigger("choosePlaylist");
        tryVerify(() => menu.addDialog.opened);
        view.contentY = view.contentHeight / 2 + 400;
        waitForRendering(shell);
        verify(menu.addDialog.opened);
        menu.addDialog.close();
    }

    function test_a_card_waits_for_the_songs_it_plays() {
        const shell = makeShell("/music/browse?view=timeline");
        const player = createTemporaryObject(playerComponent, testCase);
        shell.routeView.currentScreen.controller = player;
        const view = flickable(shell);
        tryVerify(() => view.contentHeight > 5 * view.height && card(shell, "album-395") !== null);
        waitForRendering(shell);
        shell.api.holding = true;
        mouseDoubleClickSequence(card(shell, "album-395"), 40, 40);
        tryVerify(() => shell.api.held.length > 0);
        shell.outsideField.forceActiveFocus();
        view.contentY = view.contentHeight / 2;
        waitForRendering(shell);
        shell.api.release();
        tryCompare(player.playbackQueue, "started", 1);
    }

    function test_an_empty_playlist_says_so_after_back() {
        const shell = makeShell("/music/playlists/empty");
        const text = () => findChild(shell.routeView.currentScreen, "musicPlaylistDetailEmpty");
        tryVerify(() => text() !== null && text().visible);
        waitForRendering(shell);
        const y = text().mapToItem(shell, 0, 0).y;
        shell.router.navigate("/movies/movie-1");
        verify(shell.router.back());
        tryVerify(() => text() !== null && text().visible);
        waitForRendering(shell);
        tryVerify(() => text().mapToItem(shell, 0, 0).y === y);
        verify(!findChild(shell.routeView.currentScreen, "musicPlaylistTrack-0"));
    }

    function test_the_focus_comes_back_from_a_button_to_its_row() {
        const shell = makeShell("/music/playlists/long");
        shell.routeView.currentScreen.auth = createTemporaryObject(memberComponent, testCase);
        tryVerify(() => shell.routeView.currentScreen.canEditSongs && card(shell, "song-1") !== null);
        waitForRendering(shell);
        const row = card(shell, "song-1");
        row.forceActiveFocus();
        keyClick(Qt.Key_Right);
        compare(shell.Window.activeFocusItem, row.moveUpButton);
        keyClick(Qt.Key_Left);
        compare(shell.Window.activeFocusItem, row);

        // The first song cannot move up any further, which takes the focus from the button.
        keyClick(Qt.Key_Right);
        row.canMoveUp = false;
        compare(shell.Window.activeFocusItem, row);
    }

    function test_a_tile_opens_with_the_keyboard_data() {
        return [
            { tag: "genre", route: "/movies/genres", key: "genre-50", opens: "/movies/browse?genre=genre-50" },
            { tag: "home genre", route: "/movies", key: "genre:genre-5", opens: "/movies/browse?genre=genre-5" },
            { tag: "home franchise", route: "/movies", key: "franchise:2", opens: "/movies/franchises/2" },
            { tag: "home collection", route: "/movies", key: "collection:collection-2",
              opens: "/movies/collections/collection-2" },
            { tag: "collection", route: "/movies/collections", key: "collection:collection-20",
              opens: "/movies/collections/collection-20" },
            { tag: "franchise", route: "/movies/collections", key: "franchise:20", opens: "/movies/franchises/20" },
            { tag: "credit", route: "/movies/movie-2", key: "credit-40", opens: "/people/person-40" }
        ];
    }

    function test_a_tile_opens_with_the_keyboard(row) {
        const shell = makeShell(row.route);
        focusCard(shell, row.key);
        const tile = card(shell, row.key);
        verify(tile.activeFocusOnTab);
        verify(findChild(tile, "focusRing").visible);
        keyClick(Qt.Key_Tab);
        verify(!tile.activeFocus);
        verify(!findChild(tile, "focusRing").visible);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(tile.activeFocus, "Tab reaches the tile");
        keyClick(Qt.Key_Space);
        compare(shell.router.route, row.opens);

        verify(shell.router.back());
        tryVerify(function() { return card(shell, row.key) !== null && card(shell, row.key).activeFocus; });
        keyClick(Qt.Key_Return);
        compare(shell.router.route, row.opens);
    }

    function test_tab_scrolls_to_a_card_outside_the_view() {
        const shell = makeShell("/movies/genres");
        focusCard(shell, "genre-50");
        const view = flickable(shell);
        view.contentY = 0;
        card(shell, "genre-50").focus = false;
        card(shell, "genre-50").forceActiveFocus();
        compare(view.contentY, 0, "only Tab scrolls");

        const seen = function(key) {
            const y = card(shell, key).mapToItem(view, 0, 0).y;
            return y >= 0 && y + card(shell, key).height <= view.height;
        };
        verify(!seen("genre-51"));
        keyClick(Qt.Key_Tab);
        verify(card(shell, "genre-51").activeFocus);
        verify(seen("genre-51"));

        card(shell, "genre-10").forceActiveFocus();
        verify(!seen("genre-9"));
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(card(shell, "genre-9").activeFocus);
        verify(seen("genre-9"));
    }

    function test_back_to_the_franchises_link_returns_to_where_the_member_scrolled() {
        const shell = makeShell("/movies/collections?section=franchises");
        const page = shell.routeView.currentScreen;
        const view = flickable(shell);
        tryVerify(function() { return view.contentY > 0 && Math.abs(view.contentY - page.franchisesTop) < 1; });
        const y = view.contentY - 120;
        view.contentY = y;
        shell.router.navigate("/movies/collections/collection-1");
        verify(shell.router.back());
        tryVerify(function() { return flickable(shell).contentY === y; }, 2000, "scroll position restored");
        wait(100);
        compare(flickable(shell).contentY, y);
    }

    function test_the_back_link_returns_to_the_searched_list_data() {
        return [
            { tag: "people", list: "/people?q=person", titles: ["/people/person-1"], link: "personBackButton",
              text: "Back to People", elsewhere: "/people" },
            { tag: "a page of a person's credits", list: "/people?q=person",
              titles: ["/people/person-1", "/people/person-1?kind=series", "/people/person-1?kind=series&page=2"],
              link: "personBackButton", text: "Back to People", elsewhere: "/people" },
            { tag: "directors", list: "/movies/directors?q=person", titles: ["/movies/directors/person-1"],
              link: "directorBackLink", text: "Back to Directors", elsewhere: "/movies/directors" },
            { tag: "a page of a director's movies", list: "/movies/directors?q=person",
              titles: ["/movies/directors/person-1", "/movies/directors/person-1?page=2"],
              link: "directorBackLink", text: "Back to Directors", elsewhere: "/movies/directors" },
            { tag: "a director's profile", list: "/movies/directors?q=person",
              titles: ["/movies/directors/person-1", "/people/person-1", "/people/person-1?kind=series"],
              link: "personBackButton", text: "Back to Directors", elsewhere: "/people" }
        ];
    }

    function test_the_back_link_returns_to_the_searched_list(row) {
        const shell = makeShell(row.list);
        const last = row.titles[row.titles.length - 1];
        const link = function() {
            tryVerify(function() {
                const screen = shell.routeView.currentScreen;
                return screen !== null && screen.route === last && findChild(screen, row.link) !== null;
            });
            return findChild(shell.routeView.currentScreen, row.link);
        };
        for (const title of row.titles) shell.router.navigate(title);
        compare(link().text, row.text);
        link().activate();
        compare(shell.router.route, row.list);
        verify(shell.router.forward(), "the pages of the title stay in the history");
        compare(shell.router.route, row.titles[0]);

        shell.router.navigate("/movies/browse");
        shell.router.navigate(last);
        link().activate();
        compare(shell.router.route, row.elsewhere);
    }

    function test_back_returns_to_the_credits_a_person_showed_before() {
        const shell = makeShell("/people/person-1");
        tryVerify(function() { return shell.routeView.currentScreen.creditsKind === "movie"; });
        shell.routeView.currentScreen.kindTabsControl.tabSelected("series");
        compare(shell.router.route, "/people/person-1?kind=series");
        verify(shell.router.back());
        compare(shell.router.route, "/people/person-1");
        tryVerify(function() {
            const screen = shell.routeView.currentScreen;
            return screen !== null && screen.creditsKind === "movie";
        });
    }

    function test_details_opened_from_the_menu_return_to_the_card() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        const item = card(shell, "movie-40");
        shell.outsideField.forceActiveFocus();
        mouseClick(item, 40, 40, Qt.RightButton);
        tryCompare(item.menu.menu, "opened", true);
        waitForRendering(shell);
        const labels = item.menu.entries.map(function(entry) { return entry.id; });
        item.menu.menu.triggerIndex(labels.indexOf("open"));
        compare(shell.router.route, "/movies/movie-40");
        verify(shell.router.back());
        verifyRestored(shell, "movie-40", y);
    }

    function test_back_waits_for_the_data_and_leaves_a_field_in_use_alone() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        shell.router.navigate("/movies/movie-1");
        shell.api.holding = true;
        verify(shell.router.back());
        // Leaving and returning before the data arrives keeps the stored position.
        shell.router.navigate("/movies/genres");
        verify(shell.router.back());
        wait(50);
        shell.outsideField.forceActiveFocus();
        shell.api.release();
        tryVerify(function() { return flickable(shell).contentY === y; }, 2000, "scroll position restored");
        verify(shell.outsideField.activeFocus, "the field keeps the keyboard");
    }

    function test_back_loads_the_pages_shown_more_added() {
        const shell = makeShell("/tv");
        const row = shell.routeView.currentScreen.browser.continueRow;
        tryVerify(function() { return row.showMoreButton.visible; });
        row.showMoreButton.activate();
        tryVerify(function() { return row.items.length === 40; });
        const y = focusCard(shell, "Continue Watching:episode-35");
        shell.router.navigate("/tv/episodes/episode-35");
        verify(shell.router.back());
        verifyRestored(shell, "Continue Watching:episode-35", y);
        compare(shell.routeView.currentScreen.browser.continueRow.items.length, 40);
    }

    function test_a_sorted_list_keeps_the_filters_that_are_not_applied_yet() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        const page = shell.routeView.currentScreen;
        page.yearField.text = "1999";
        page.watchedDraft = "unwatched";
        page.changeSort("year_desc");
        compare(shell.router.route, "/movies/browse?sort=year_desc");
        compare(page.route, "/movies/browse?sort=year_desc");
        compare(shell.routeView.currentScreen, page);
        compare(page.yearField.text, "1999");
        compare(page.watchedDraft, "unwatched");
        tryVerify(function() { return flickable(shell).contentY === 0; }, 2000, "the sorted list starts at the top");

        verify(shell.router.back());
        compare(page.sort, "title_asc");
        verifyRestored(shell, "movie-40", y);

        page.toggleView();
        compare(page.viewMode, "list");
        tryVerify(function() { return flickable(shell).contentY === 0; }, 2000, "the other view starts at the top");
    }

    function test_back_returns_to_the_season_and_page_before() {
        const shell = makeShell("/tv/series/series-1");
        const page = shell.routeView.currentScreen;
        tryCompare(page, "selectedSeasonId", "season-1");
        const listed = function(season, number) {
            tryVerify(function() {
                const reads = shell.api.requests.filter(request => request.path === "/api/tv/series/series-1/episodes");
                if (reads.length === 0) return false;
                const last = reads[reads.length - 1].query;
                return last.season === season && last.page === number && page.selectedSeasonId === season;
            });
        };
        listed("season-1", 1);
        page.selectSeason("season-2");
        listed("season-2", 1);
        page.setEpisodesPage(2);
        listed("season-2", 2);
        verify(shell.router.back());
        listed("season-2", 1);
        verify(shell.router.back());
        listed("season-1", 1);
        compare(shell.routeView.currentScreen, page);
    }

    function test_a_change_that_reloads_the_page_keeps_the_position() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        shell.api.holding = true;
        card(shell, "movie-40").menu.markWatched(true);
        // The change itself, and the list that is read again after it.
        for (let turn = 0; turn < 2; ++turn) {
            tryVerify(function() { return shell.api.held.length > 0; });
            shell.api.release();
            shell.api.holding = true;
        }
        shell.api.release();
        verifyRestored(shell, "movie-40", y);
    }

    function test_closing_the_player_keeps_the_focused_row_of_the_updated_list() {
        const shell = makeShell("/tv/series/series-1");
        const y = focusCard(shell, "episode-20");
        const area = scrollArea(shell.routeView.currentScreen);
        tryVerify(function() { return area.settled; });
        const before = card(shell, "episode-20").episode.videos[0].positionSeconds;
        shell.player.playerOpen = true;
        shell.player.playerOpen = false;
        tryVerify(function() { return card(shell, "episode-20").episode.videos[0].positionSeconds > before; });
        verifyRestored(shell, "episode-20", y);
    }

    function test_a_member_who_scrolls_while_the_page_loads_stays_there() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        const area = scrollArea(shell.routeView.currentScreen);
        tryVerify(function() { return area.settled; });
        shell.routeView.currentScreen.changeSort("year_desc");
        tryVerify(function() { return area.settled && area.flickableItem.contentY === 0; });
        area.flickableItem.contentY = y;
        shell.api.holding = true;
        verify(shell.router.back());
        tryVerify(function() { return area.pending !== null; });
        mouseWheel(area, 200, 200, 0, 120);
        tryVerify(function() { return area.pending === null; });
        tryVerify(function() { return !area.flickableItem.moving; });
        const scrolled = area.flickableItem.contentY;
        verify(scrolled !== y);
        shell.api.release();
        tryVerify(function() { return area.settled; });
        compare(area.flickableItem.contentY, scrolled);
    }

    function test_a_new_visit_starts_at_the_top_and_other_pages_are_unchanged() {
        const shell = makeShell("/movies/browse");
        focusCard(shell, "movie-40");
        shell.router.navigate("/movies/movie-1");
        shell.router.navigate("/movies/browse");
        tryVerify(function() { return card(shell, "movie-40") !== null; });
        wait(100);
        compare(flickable(shell).contentY, 0);

        shell.router.navigate("/music/albums");
        tryCompare(shell.routeView.currentMatch, "name", "music.albums");
        shell.router.navigate("/music/artists");
        verify(shell.router.back());
        tryCompare(shell.routeView.currentMatch, "name", "music.albums");
        compare(shell.router.route, "/music/albums");
        tryVerify(function() { return shell.routeView.currentScreen.activeFocus; });
    }
}
