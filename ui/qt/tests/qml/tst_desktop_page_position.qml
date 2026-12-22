import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell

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
            property alias router: routerItem
            property alias routeView: routeViewItem
            property alias outsideField: outsideFieldItem
            property QtObject player: QtObject { property bool playerOpen: false }

            DesktopRouter { id: routerItem }

            DesktopRouteView {
                id: routeViewItem
                anchors.fill: parent
                router: routerItem
                controller: shell.player
                onScreenLoaded: function(screen) {
                    screen.api = shell.api;
                    if (typeof screen.load === "function") screen.load();
                }
            }

            TextInput { id: outsideFieldItem }
        }
    }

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

    function answer(method, path, body, query) {
        if (path === "/api/movies/" || path === "/api/user/movies/loved") return ok(movies(60), { last_page: 1 });
        if (path === "/api/movies/discovery") {
            return ok({ featured: null, recentlyAdded: movies(12), genres: [], franchises: [] });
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
            return ok({ movies: movies(20), people: [], franchises: [], collections: [] });
        }
        if (path === "/api/user/movies/loved/state") return ok({});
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
                        seasons: [{ publicId: "season-1", number: 1, ownedCount: 30, totalCount: 30 }] });
        }
        if (path === "/api/tv/series/series-1/episodes") {
            const episodes = [];
            for (let i = 0; i < 30; ++i) {
                // Every read brings a new position, as watching between two reads does.
                episodes.push({ publicId: "episode-" + i, name: "Episode " + i, watched: false,
                                videos: [{ publicId: "video-" + i, positionSeconds: ++reads }] });
            }
            return ok(episodes, { last_page: 1 });
        }
        if (path === "/api/people/person-1") return ok({ publicId: "person-1", name: "Person 1", movieCount: 60 });
        if (path === "/api/people/person-1/credits") {
            return ok(movies(60).map(function(movie) { return Object.assign({ kind: "movie", roles: [] }, movie); }),
                      { last_page: 1 });
        }
        if (path === "/api/movies/collections" || path === "/api/movies/franchises") {
            const groups = [];
            for (let i = 0; i < 24; ++i) {
                groups.push({ publicId: "collection-" + i, collectionId: i, name: "Collection " + i, count: 2 });
            }
            return ok(groups, { last_page: 1 });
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
        tryVerify(function() { return card(shell, key).activeFocus; }, 2000, "focused card restored");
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
            { tag: "search", route: "/search?q=item&scope=all", key: "song:music-12" }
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
        row.showMoreButton.activate();
        compare(row.items.length, 40);
        const y = focusCard(shell, "Continue Watching:episode-35");
        shell.router.navigate("/tv/episodes/episode-35");
        verify(shell.router.back());
        verifyRestored(shell, "Continue Watching:episode-35", y);
        compare(shell.routeView.currentScreen.browser.continueRow.items.length, 40);
    }

    function test_a_change_that_reloads_the_page_keeps_the_position() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        shell.api.holding = true;
        card(shell, "movie-40").menu.markWatched(true);
        shell.api.release();
        shell.api.holding = true;
        wait(50);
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
        verify(card(shell, "episode-20").episode.videos[0].positionSeconds > before);
        verifyRestored(shell, "episode-20", y);
    }

    function test_a_member_who_scrolls_while_the_page_loads_stays_there() {
        const shell = makeShell("/movies/browse");
        const y = focusCard(shell, "movie-40");
        const area = scrollArea(shell.routeView.currentScreen);
        tryVerify(function() { return area.settled; });
        shell.api.holding = true;
        shell.routeView.currentScreen.load();
        verify(area.pending !== null);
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
