import QtQuick
import QtTest
import Baander.Desktop.Shell

TestCase {
    id: testCase
    name: "DesktopRouter"
    when: windowShown

    Component {
        id: routerComponent
        DesktopRouter {}
    }

    function test_navigation_history_and_media_sync() {
        const router = createTemporaryObject(routerComponent, testCase.Window.window.contentItem);
        verify(router !== null);
        compare(router.route, "/music");
        compare(router.path, "/music");
        compare(router.mediaMode, "music");
        compare(router.historyLength, 1);
        verify(!router.canGoBack);
        verify(!router.canGoForward);

        router.navigate("/music/albums");
        compare(router.route, "/music/albums");
        compare(router.mediaMode, "music");
        compare(router.historyLength, 2);
        verify(router.canGoBack);
        verify(!router.canGoForward);

        router.navigate("/movies/browse");
        compare(router.route, "/movies/browse");
        compare(router.mediaMode, "movies");
        compare(router.historyLength, 3);

        verify(router.back());
        compare(router.route, "/music/albums");
        compare(router.mediaMode, "music");
        verify(router.canGoForward);
        verify(router.forward());
        compare(router.route, "/movies/browse");
        compare(router.mediaMode, "movies");

        router.navigate("/movies/arrival");
        compare(router.mediaMode, "movies");
        verify(!router.canGoForward);
        compare(router.historyLength, 4);

        // Leaving the media roots keeps the active media mode, matching the web shell.
        router.navigate("/settings");
        compare(router.mediaMode, "movies");
        compare(router.path, "/settings");

        router.replace("/equalizer");
        compare(router.route, "/equalizer");
        compare(router.historyLength, 5);
    }

    function test_each_history_entry_keeps_what_its_page_remembered() {
        const router = createTemporaryObject(routerComponent, testCase.Window.window.contentItem);
        let left = [];
        router.leaving.connect(function() {
            left.push(router.route);
            router.remember("position", router.route);
        });

        router.navigate("/movies/browse");
        router.navigate("/movies/one");
        compare(router.recall("position"), undefined);
        router.navigate("/movies/one");
        compare(left, ["/music", "/movies/browse"]);

        verify(router.back());
        compare(router.recall("position"), "/movies/browse");
        verify(router.forward());
        compare(router.recall("position"), "/movies/one");

        // A new branch and a replaced entry start without memories.
        verify(router.back());
        router.navigate("/movies/two");
        compare(router.recall("position"), undefined);
        verify(router.back());
        router.replace("/movies/genres");
        compare(router.recall("position"), undefined);
        verify(router.back());
        compare(router.recall("position"), "/music");
    }

    function test_switch_media_navigates_to_root_and_query_helpers() {
        const router = createTemporaryObject(routerComponent, testCase.Window.window.contentItem);
        verify(router.switchMedia("music"));
        router.navigate("/music/playlists/one");
        verify(router.switchMedia("podcasts"));
        compare(router.route, "/podcasts");
        compare(router.mediaMode, "podcasts");
        verify(!router.switchMedia("cinema"));

        router.navigate("/search?q=neon%20indian&scope=music");
        compare(router.path, "/search");
        compare(router.query.q, "neon indian");
        compare(router.query.scope, "music");
        compare(router.searchPath("echoes", "tv"), "/search?q=echoes&scope=tv");
        compare(router.normalizePath("music//albums/"), "/music/albums");
        compare(router.routeForMedia("ebooks"), "/reading");
        router.navigate("/reading/publications/harbour");
        compare(router.mediaMode, "ebooks");
    }

    function test_duplicate_navigation_is_ignored() {
        const router = createTemporaryObject(routerComponent, testCase.Window.window.contentItem);
        router.navigate("/music");
        compare(router.historyLength, 1);
        router.navigate("/settings");
        router.navigate("/settings");
        compare(router.historyLength, 2);
        verify(router.back());
        compare(router.route, "/music");
        verify(router.forward());
        compare(router.route, "/settings");
        compare(router.forward(), false);
        verify(router.back());
        compare(router.back(), false);
    }

    function test_back_can_skip_entries_and_keeps_them_for_forward() {
        const router = createTemporaryObject(routerComponent, testCase);
        router.navigate("/people");
        router.navigate("/people/person-1");
        router.navigate("/people/person-1?kind=series");
        verify(!router.back(4));
        compare(router.route, "/people/person-1?kind=series");
        verify(router.back(2));
        compare(router.route, "/people");
        verify(router.forward());
        compare(router.route, "/people/person-1");
    }
}
