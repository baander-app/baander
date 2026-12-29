import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell
import Baander.Test
import "fake_now_playing.js" as FakeNowPlaying

TestCase {
    id: testCase
    name: "DesktopShell"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeUiModeComponent
        QtObject {
            property string mode: "desktop"
            property bool isDesktop: mode === "desktop"
            property int switchTvCalls: 0
            property int switchDesktopCalls: 0
            property bool explained: false
            function tvModeExplained() { return explained; }
            function setTvModeExplained() { explained = true; }
            function switchToTv() { switchTvCalls += 1; mode = "tv"; }
            function switchToDesktop() { switchDesktopCalls += 1; mode = "desktop"; }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject playbackQueue: QtObject {
                id: queue
                property var queue: [
                    { title: "Track One", artistName: "ABBA", albumName: "Gold", length: 200, publicId: "song-1" },
                    { title: "Track Two", artistName: "ABBA", albumName: "Arrival", length: 180, publicId: "song-2" }
                ]
                property int currentIndex: 0
                property var currentTrack: queue.length > 0 ? queue[0] : ({})
                property string currentTitle: queue.length > 0 ? queue[0].title : ""
                property string currentSubtitle: queue.length > 0 ? queue[0].artistName : ""
                property string sourceTitle: "Gold"
                property bool playing: true
                property bool hasQueue: queue.length > 0
                property int playAtCalls: 0
                property int previousCalls: 0
                property int nextCalls: 0
                function playAt(index) { playAtCalls += 1; currentIndex = index; }
                function previous() { previousCalls += 1; if (currentIndex > 0) currentIndex -= 1; }
                function next() { nextCalls += 1; if (currentIndex + 1 < queue.length) currentIndex += 1; }
                function togglePlaying() { playing = !playing; }
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({ title: "Track One", artistName: "ABBA", albumName: "Gold", publicId: "song-1", length: 200 })
                property int currentIndex: 0
                property real position: 30
                property real duration: 200
                property bool paused: false
                property real volume: 0.8
                property string state: "playing"
                property string outputMode: "bit-perfect"
                property int toggleCount: 0
                property int previousCount: 0
                property int nextCount: 0
                property int seekCount: 0
                property real lastSeek: -1
                property int volumeCalls: 0
                property real lastVolume: -1
                property bool muted: false
                property bool shuffle: false
                property string repeat: "off"
                property bool recovering: false
                property string errorMessage: ""
                function togglePause() { toggleCount += 1; paused = !paused; state = paused ? "paused" : "playing"; }
                function toggleMute() { muted = !muted; }
                function toggleShuffle() { shuffle = !shuffle; }
                function toggleRepeat() { repeat = repeat === "off" ? "all" : (repeat === "all" ? "one" : "off"); }
                function previous() { previousCount += 1; }
                function next() { nextCount += 1; }
                function seek(seconds) { seekCount += 1; lastSeek = seconds; position = seconds; }
                function setVolume(level) { volumeCalls += 1; lastVolume = level; volume = level; }
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
                property bool paused: true
                property real position: 0
                property real duration: 0
                property real volume: 0.8
                property int toggleCount: 0
                function togglePause() { toggleCount += 1; paused = !paused; }
                function seek(seconds) { position = seconds; }
                function setVolume(level) { volume = level; }
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: [{ text: "First line" }, { text: "Second line" }]
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: 1
                property int position: 0
                property int loadCount: 0
                property int reloadCount: 0
                function load(id) { songId = id; loadCount += 1; }
                function setPosition(value) { position = value; }
                function lineIndexForPosition(value) { return currentLine; }
                function reload() { reloadCount += 1; }
            }
            readonly property var nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: musicEngine, videoEngine: videoEngine, playerOpen: playerOpen })
            property bool playerOpen: false
            property string noticeMessage: ""
        }
    }

    Component {
        id: shellComponent
        DesktopShell { anchors.fill: parent }
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** The account has the given sidebar for music, and none for the other media types. */
    function createShell(musicSections) {
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const uiMode = createTemporaryObject(fakeUiModeComponent, testCase.Window.window.contentItem);
        const client = createTemporaryObject(clientComponent, testCase, { server: {
            request: (method, path, body, query, callback) => callback({
                ok: true, status: 200, data: { data: { sections: path.endsWith("/music") ? musicSections || [] : [] } }
            })
        } });
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: controller, uiMode: uiMode, client: client, auth: ({ authenticated: true })
        });
        wait(0);
        return { controller: controller, uiMode: uiMode, shell: shell };
    }

    function test_shell_layout_route_view_and_sidebar_navigation() {
        const f = createShell();
        const shell = f.shell;
        verify(shell !== null);
        verify(shell.visible);
        tryVerify(function() {
            return shell.routeView.currentScreen !== null
                && shell.routeView.currentScreen.routeName === "music.home";
        });
        compare(shell.router.path, "/music");
        compare(shell.sidebar.width, 224);
        compare(shell.sidebar.activeNavRoute, "/music");
        compare(shell.sidebar.sectionsRepeater.count, 5);
        compare(shell.sidebar.mediaRepeater.count, 3);
        compare(shell.contextPanel.visible, true);
        compare(shell.contextPanel.width, 360);
        compare(shell.nowPlayingBar.visible, true);
        compare(shell.routeView.currentScreen.title, "Music");
        compare(shell.routeView.currentScreen.routeName, "music.home");

        const moviesButton = shell.sidebar.mediaRepeater.itemAt(1);
        compare(moviesButton.media, "movies");
        moviesButton.activate();
        wait(0);
        compare(shell.router.path, "/movies");
        compare(shell.router.mediaMode, "movies");
        compare(shell.sidebar.activeNavRoute, "/movies");
        tryVerify(function() {
            return shell.routeView.currentScreen !== null;
        });
        tryCompare(shell.routeView.currentScreen, "routeName", "movies.home");

        shell.navigate("/music/albums");
        wait(0);
        compare(shell.router.path, "/music/albums");
        compare(shell.sidebar.activeNavRoute, "/music/albums");
        tryCompare(shell.routeView.currentScreen, "routeName", "music.albums");

        shell.navigate("/music/albums/album-1");
        wait(0);
        compare(shell.routeView.currentMatch.params.publicId, "album-1");
        tryCompare(shell.routeView.currentScreen, "routeName", "music.album");
        compare(shell.routeView.currentScreen.param("publicId"), "album-1");

        shell.navigate("/unknown/route");
        wait(0);
        compare(shell.router.path, "/music");
        tryCompare(shell.routeView.currentScreen, "routeName", "music.home");

        shell.sidebar.searchInput.text = "abba";
        shell.sidebar.searchInput.accepted();
        wait(0);
        compare(shell.router.route, "/search?q=abba&scope=music");
        tryCompare(shell.routeView.currentScreen, "routeName", "search");

        shell.sidebar.collapseButton.activate();
        wait(0);
        compare(shell.sidebar.collapsed, true);
        compare(shell.sidebar.width, 56);
        shell.sidebar.collapseButton.activate();
        wait(0);
        compare(shell.sidebar.collapsed, false);
        compare(shell.sidebar.width, 224);
    }

    function test_every_route_manifest_entry_loads_its_placeholder_screen() {        const f = createShell();
        const shell = f.shell;
        const routes = shell.routeView.routes;
        compare(routes.length, 54);
        let staticCount = 0;
        for (let i = 0; i < routes.length; ++i) {
            const route = routes[i];
            staticCount += 1;
            const path = route.pattern.replace(/:[A-Za-z]+/g, "sample");
            shell.navigate(path);
            wait(0);
            tryCompare(shell.routeView.currentScreen, "routeName", route.name);
            compare(shell.routeView.currentMatch.path, path);
            if (route.name !== "music.home") verify(shell.router.path === path);
        }
        compare(staticCount, routes.length);
        const routeNames = routes.map(function(route) { return route.name; });
        const removed = [
            "music.recommended", "podcasts.browse", "podcasts.episodes", "podcasts.subscriptions",
            "podcasts.discover", "podcasts.trending", "concerts.browse", "concerts.venues",
            "concerts.artists", "concerts.nearby", "concerts.recommended", "ebooks.browse",
            "ebooks.authors", "ebooks.series", "ebooks.shelves", "ebooks.readingLists",
            "ebooks.recommended", "notFound"
        ];
        for (let r = 0; r < removed.length; ++r) verify(routeNames.indexOf(removed[r]) < 0);
        verify(routeNames.indexOf("music.radio") >= 0);
        verify(routeNames.indexOf("downloads") >= 0);

        const deadPaths = [
            { path: "/music/recommended", root: "/music", routeName: "music.home" },
            { path: "/podcasts/browse", root: "/podcasts", routeName: "podcasts.home" },
            { path: "/podcasts/episodes", root: "/podcasts", routeName: "podcasts.home" },
            { path: "/podcasts/subscriptions", root: "/podcasts", routeName: "podcasts.home" },
            { path: "/podcasts/discover", root: "/podcasts", routeName: "podcasts.home" },
            { path: "/podcasts/trending", root: "/podcasts", routeName: "podcasts.home" },
            { path: "/concerts/browse", root: "/concerts", routeName: "concerts.home" },
            { path: "/concerts/venues", root: "/concerts", routeName: "concerts.home" },
            { path: "/concerts/artists", root: "/concerts", routeName: "concerts.home" },
            { path: "/concerts/nearby", root: "/concerts", routeName: "concerts.home" },
            { path: "/concerts/recommended", root: "/concerts", routeName: "concerts.home" },
            { path: "/ebooks/browse", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/ebooks/authors", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/ebooks/series", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/ebooks/shelves", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/ebooks/reading-lists", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/ebooks/recommended", root: "/ebooks", routeName: "ebooks.home" },
            { path: "/tv/networks", root: "/tv", routeName: "tv.home" },
            { path: "/tv/genres", root: "/tv", routeName: "tv.home" },
            { path: "/tv/watchlists", root: "/tv", routeName: "tv.home" },
            { path: "/tv/recommended", root: "/tv", routeName: "tv.home" }
        ];
        for (let p = 0; p < deadPaths.length; ++p) {
            shell.navigate("/music");
            wait(0);
            shell.navigate(deadPaths[p].path);
            wait(0);
            compare(shell.router.path, deadPaths[p].root);
            tryCompare(shell.routeView.currentScreen, "routeName", deadPaths[p].routeName);
        }

        shell.navigate("/music/radio");
        wait(0);
        tryCompare(shell.routeView.currentScreen, "routeName", "music.radio");
        verify(shell.routeView.currentScreen.routeName === "music.radio");

        const podcastSchemas = shell.sidebar.model.sectionsFor("podcasts");
        compare(podcastSchemas.map(section => section.label), ["Quick Jump", "Yours"]);
        compare(podcastSchemas[0].items.length, 1);
        compare(shell.sidebar.model.routeForItem(podcastSchemas[0].items[0]), "/podcasts");
        const musicItems = [];
        const musicSchemas = shell.sidebar.model.sectionsFor("music");
        for (let s = 0; s < musicSchemas.length; ++s) {
            for (let ii = 0; ii < musicSchemas[s].items.length; ++ii)
                musicItems.push(shell.sidebar.model.routeForItem(musicSchemas[s].items[ii]));
        }
        verify(musicItems.indexOf("/music/recommended") < 0);
        verify(musicItems.indexOf("/music/radio") >= 0);
    }

    ScreenReader { id: reader }

    /** What Tab reaches in the shell, starting at the page. */
    function tabStops(shell) {
        const window = testCase.Window.window;
        const stops = [];
        let next = shell.routeView.currentScreen.nextItemInFocusChain();
        while (stops.indexOf(next) < 0 && stops.length < 500) {
            stops.push(next);
            next = next.nextItemInFocusChain();
        }
        return stops.map(stop => {
            stop.forceActiveFocus(Qt.TabFocusReason);
            return window.activeFocusItem;
        });
    }

    function test_every_page_has_a_name_and_so_does_every_control_that_tab_reaches() {
        const shell = createShell().shell;
        const unnamed = [];
        for (const route of shell.routeView.routes) {
            shell.navigate(route.pattern.replace(/:[A-Za-z]+/g, "sample"));
            wait(0);
            tryCompare(shell.routeView.currentScreen, "routeName", route.name);
            const page = reader.read(shell.routeView.currentScreen);
            compare(page.role, "Pane", route.name);
            compare(page.name, route.title);
            for (const item of tabStops(shell)) {
                const heard = reader.read(item);
                if (heard.role === "NoRole" || (heard.name || heard.description).length === 0) unnamed.push(route.name + ": " + (item.objectName || item));
            }
        }
        compare(unnamed.filter((entry, index) => unnamed.indexOf(entry) === index).join("\n"), "");
    }

    function test_tab_goes_on_from_the_page_that_has_opened() {
        const window = testCase.Window.window;
        const openPage = () => {
            const view = createShell().shell;
            view.navigate("/settings");
            tryVerify(() => view.routeView.currentScreen !== null && window.activeFocusItem === view.routeView.currentScreen);
            return view.routeView.currentScreen;
        };
        let page = openPage();
        keyClick(Qt.Key_Tab);
        verify(page.activeFocus && window.activeFocusItem !== page);
        const first = window.activeFocusItem.objectName;

        page = openPage();
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(!page.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(page.activeFocus);
        compare(window.activeFocusItem.objectName, first);
    }

    function test_the_collapsed_sidebar_keeps_the_names_of_its_entries() {
        const shell = createShell().shell;
        const names = () => tabStops(shell).filter(stop => stop.objectName.startsWith("desktopNavItem-")).map(stop => reader.read(stop).name);
        const wide = names();
        verify(wide.length > 0 && wide.every(name => name.length > 0));
        shell.toggleSidebar();
        tryCompare(shell.sidebar, "collapsed", true);
        compare(names(), wide);
    }

    function test_the_sidebar_marks_one_entry_as_the_current_page_data() {
        return [
            { tag: "/music/albums/album-1", label: "Albums" },
            { tag: "/movies", label: "Home" },
            { tag: "/movies/browse", label: "All Movies" },
            { tag: "/tv/browse", label: "Browse" }
        ];
    }

    function test_the_sidebar_marks_one_entry_as_the_current_page(row) {
        const shell = createShell().shell;
        const current = () => {
            const labels = [];
            const sections = shell.sidebar.sectionsRepeater;
            for (let s = 0; s < sections.count; ++s) {
                const items = sections.itemAt(s).itemsRepeater;
                for (let i = 0; i < items.count; ++i) if (items.itemAt(i).current) labels.push(items.itemAt(i).text);
            }
            return labels;
        };
        shell.navigate(row.tag);
        tryVerify(() => current().length > 0);
        compare(current(), [row.label]);
        shell.toggleSidebar();
        tryCompare(shell.sidebar, "collapsed", true);
        compare(current(), [row.label]);
    }

    function test_the_sidebar_lists_the_tv_libraries_beside_the_saved_sections() {
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            controller: createTemporaryObject(fakeControllerComponent, testCase),
            uiMode: createTemporaryObject(fakeUiModeComponent, testCase),
            auth: ({ authenticated: true }),
            client: createTemporaryObject(clientComponent, testCase, { server: {
                request: (method, path, body, query, callback) => callback({
                    ok: true, status: 200,
                    data: path.endsWith("/api/libraries")
                        ? { data: [{ publicId: "orbit", name: "Orbit", type: "tv_show" }, { publicId: "archive", name: "Archive", type: "tv_show" }] }
                        : { data: { sections: path.endsWith("/tv") ? [{ id: "tv-library", label: "Library", type: "navigation", items: [
                            { id: "tv-shows", type: "page_link", label: "Shows", icon: "disc", config: { route: "/tv/shows" } }] }] : [] } }
                })
            } })
        });
        const labels = () => shell.sidebar.sections.map(section => section.items.map(item => item.label).join());
        verify(!labels().includes("Orbit,Archive"));

        shell.router.switchMedia("tv");
        tryVerify(() => labels().includes("Orbit,Archive"));
        compare(labels(), ["Shows", "Orbit,Archive"]);

        shell.navigate("/tv/shows?library=archive");
        compare(shell.sidebar.activeNavRoute, "/tv/shows?library=archive");
        shell.navigate("/tv/shows");
        compare(shell.sidebar.activeNavRoute, "/tv/shows");
    }

    function test_sidebar_scroll_resets_when_media_changes() {
        const sections = [];
        for (let i = 0; i < 12; ++i) {
            sections.push({
                id: "section-" + i,
                label: "Section " + i,
                type: "navigation",
                items: [{
                    id: "item-" + i,
                    type: "page_link",
                    label: "Item " + i,
                    icon: "home",
                    config: { route: "/music" }
                }]
            });
        }
        const shell = createShell(sections).shell;
        const flick = shell.sidebar.navScroll.flickableItem;
        tryVerify(() => flick.contentHeight > flick.height);
        flick.contentY = 120;
        wait(0);
        verify(flick.contentY > 0);
        shell.router.switchMedia("movies");
        wait(0);
        compare(shell.router.mediaMode, "movies");
        compare(flick.contentY, 0);
    }

    function footerLabels(shell) {
        const footer = shell.sidebar.footerRepeater;
        return Array.from({ length: footer.count }, (_, i) => footer.itemAt(i).text);
    }

    /** Where the entries of the footer and the bell are, from left to right. */
    function footerPlaces(shell) {
        const sidebar = shell.sidebar;
        const footer = sidebar.footerRepeater;
        return Array.from({ length: footer.count }, (_, i) => footer.itemAt(i)).concat(sidebar.notificationsButton)
            .map(item => item.mapToItem(sidebar, 0, 0).x);
    }

    function test_the_footer_is_one_row_that_no_media_type_changes() {
        const shell = createShell().shell;
        const sidebar = shell.sidebar;
        compare(footerLabels(shell), ["Settings"]);
        shell.isAdmin = true;
        compare(footerLabels(shell), ["Settings", "Admin"]);
        wait(0);
        const places = footerPlaces(shell);
        compare(places.slice().sort((a, b) => a - b), places);
        compare(sidebar.footerRow.height, 34);
        const bell = sidebar.notificationsButton;
        compare(bell.x + bell.width, sidebar.footerRow.width);
        for (const media of ["movies", "tv", "music"]) {
            shell.router.switchMedia(media);
            wait(0);
            compare(footerLabels(shell), ["Settings", "Admin"]);
            compare(footerPlaces(shell), places);
        }

        const footer = sidebar.footerRepeater;
        const gap = footer.itemAt(1).mapToItem(footer.itemAt(0), 0, 0).x - footer.itemAt(0).width;
        verify(gap > 0 && gap <= 2, "The gap is " + gap);
        for (let i = 0; i < footer.count; ++i) compare(footer.itemAt(i).iconName, "");

        footer.itemAt(0).activate();
        compare(shell.router.path, "/settings");
        tryCompare(shell.routeView.currentScreen, "routeName", "settings");
        // The fill comes, and nothing beside it moves.
        verify(footer.itemAt(0).checked && !footer.itemAt(1).checked);
        wait(0);
        compare(footerPlaces(shell), places);
        footer.itemAt(1).activate();
        compare(shell.router.path, "/admin");
        tryCompare(shell.routeView.currentScreen, "routeName", "admin.overview");
    }

    function test_the_sidebar_tells_a_reader_where_it_leads_and_which_page_is_open() {
        const shell = createShell([{ id: "own", label: "Own", type: "navigation", items: [
            { id: "home", type: "page_link", label: "Home", icon: "home", config: { route: "/music" } },
            { id: "queue", type: "panel_action", label: "Queue", icon: "list-music", config: { tab: "queue" } }] }]).shell;
        const items = shell.sidebar.sectionsRepeater.itemAt(0).itemsRepeater;
        const settings = shell.sidebar.footerRepeater.itemAt(0);
        const hears = (item, role, name, current) => {
            const heard = reader.read(item);
            compare([heard.role, heard.name, heard.description], [role, name, current ? "Current page" : ""]);
            compare(heard.states.includes("selected"), current);
            verify(!heard.states.includes("checkable"), name + " is no switch");
        };
        hears(items.itemAt(0), "Link", "Home", true);
        hears(items.itemAt(1), "Button", "Queue", false);
        hears(settings, "Link", "Settings", false);
        verify(reader.act(settings, "Press"));
        compare(shell.router.path, "/settings");
        hears(items.itemAt(0), "Link", "Home", false);
        hears(settings, "Link", "Settings", true);
    }

    function test_the_footer_is_one_tab_stop_with_the_arrow_keys() {
        const shell = createShell().shell;
        shell.isAdmin = true;
        wait(0);
        const window = testCase.Window.window;
        const footer = shell.sidebar.footerRepeater;
        const bell = shell.sidebar.notificationsButton;
        const holds = item => DesktopKeys.holds(shell.sidebar.footerRow, item);
        shell.sidebar.sectionsRepeater.itemAt(4).itemsRepeater.itemAt(1).forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Tab);
        verify(footer.itemAt(0).activeFocus);
        keyClick(Qt.Key_Right);
        verify(footer.itemAt(1).activeFocus);
        keyClick(Qt.Key_Right);
        verify(bell.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(!holds(window.activeFocusItem));
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(bell.activeFocus);
        keyClick(Qt.Key_Home);
        verify(footer.itemAt(0).activeFocus);

        // In the rail they lie under each other.
        shell.toggleSidebar();
        wait(0);
        keyClick(Qt.Key_Down);
        verify(footer.itemAt(1).activeFocus);
        keyClick(Qt.Key_Down);
        verify(bell.activeFocus);
    }

    function test_the_first_switch_to_tv_mode_asks_and_says_how_to_come_back() {
        const f = createShell();
        const question = f.shell.tvModeDialog;
        keyClick(Qt.Key_M, Qt.ControlModifier | Qt.ShiftModifier);
        tryCompare(question, "opened", true);
        verify(question.message.includes("sign-in page") && question.message.includes("\"Box settings\"") && question.message.includes("\"Switch to desktop mode\""));
        question.cancelButton.activate();
        tryCompare(question, "visible", false);
        compare(f.uiMode.switchTvCalls, 0);

        // Settings leads to the same question.
        f.shell.navigate("/settings");
        tryVerify(() => findChild(f.shell.routeView, "settingsTvModeButton") !== null);
        findChild(f.shell.routeView, "settingsTvModeButton").activate();
        tryCompare(question, "opened", true);
        question.confirmButton.activate();
        compare(f.uiMode.switchTvCalls, 1);
        compare(f.uiMode.mode, "tv");
        tryCompare(question, "visible", false);

        f.uiMode.switchToDesktop();
        findChild(f.shell.routeView, "settingsTvModeButton").activate();
        compare(f.uiMode.switchTvCalls, 2);
        verify(!question.visible);
        f.shell.switchToDesktop();
        compare(f.uiMode.switchDesktopCalls, 2);
    }

    function test_the_equalizer_opens_from_the_output_menu_of_the_player_bar() {
        const shell = createShell().shell;
        const output = shell.nowPlayingBar.destinationMenu;
        output.activate();
        tryCompare(output.menu, "opened", true);
        findChild(output.entries, "playbackDestinationEqualizer").activate();
        compare(shell.router.path, "/equalizer");
        tryCompare(shell.routeView.currentScreen, "routeName", "equalizer");
        tryCompare(output.menu, "visible", false);
    }

    function test_admin_sidebar_menu_and_back_to_app() {
        const f = createShell();
        const shell = f.shell;
        compare(shell.sidebar.adminMode, false);
        shell.isAdmin = true;
        shell.auth = { authenticated: true, isSuperAdmin: true };
        shell.router.switchMedia("movies");
        wait(0);
        const adminFooter = shell.sidebar.footerRepeater.itemAt(1);
        compare(adminFooter.entry.key, "admin");
        adminFooter.activate();
        wait(0);
        compare(shell.router.path, "/admin");
        tryCompare(shell.routeView.currentScreen, "routeName", "admin.overview");
        verify(shell.sidebar.adminMode);
        compare(shell.sidebar.brandText.text, "Admin");
        verify(!shell.sidebar.searchArea.visible);
        verify(!shell.sidebar.mediaSelector.visible);
        compare(shell.sidebar.sectionsRepeater.count, 1);
        const sections = shell.sidebar.sectionsRepeater.itemAt(0);
        compare(sections.itemsRepeater.count, 10);
        compare(sections.itemsRepeater.count, sections.sectionItems.length);
        compare(sections.itemsRepeater.itemAt(0).entryLabel, "Overview");
        compare(sections.itemsRepeater.itemAt(0).entryRoute, "/admin");
        compare(sections.itemsRepeater.itemAt(1).entryRoute, "/admin/library");
        verify(sections.itemsRepeater.itemAt(0).current);
        compare(footerLabels(shell), ["Back to app"]);
        verify(shell.sidebar.notificationsButton.visible);

        sections.itemsRepeater.itemAt(1).activate();
        wait(0);
        compare(shell.router.path, "/admin/library");
        tryCompare(shell.routeView.currentScreen, "routeName", "admin.library");
        verify(!sections.itemsRepeater.itemAt(0).current);
        verify(sections.itemsRepeater.itemAt(1).current);

        shell.sidebar.footerRepeater.itemAt(0).activate();
        wait(0);
        compare(shell.router.path, "/movies");
        tryCompare(shell.routeView.currentScreen, "routeName", "movies.home");
        compare(shell.sidebar.adminMode, false);
        compare(shell.sidebar.brandText.text, "Bånder");
        verify(shell.sidebar.searchArea.visible);
        verify(shell.sidebar.mediaSelector.visible);
        compare(shell.sidebar.sectionsRepeater.count, 5);
        compare(footerLabels(shell), ["Settings", "Admin"]);

        shell.auth = { authenticated: true, isSuperAdmin: false };
        wait(0);
        shell.sidebar.footerRepeater.itemAt(1).activate();
        wait(0);
        compare(shell.router.path, "/admin");
        compare(shell.sidebar.sectionsRepeater.itemAt(0).itemsRepeater.count, 6);
    }

    function test_context_panel_tabs_queue_details_and_lyrics() {
        const f = createShell();
        const shell = f.shell;
        const panel = shell.contextPanel;
        const bar = shell.nowPlayingBar;
        compare(panel.activeTab, "nowPlaying");
        compare(bar.titleText.text, "Track One");
        compare(bar.artistText.text, "ABBA");
        tryCompare(panel.nowPlayingTitle, "text", "Track One");
        tryCompare(panel.nowPlayingArtist, "text", "ABBA");
        compare(panel.queueList.listView.count, 2);
        compare(panel.playbackState.currentIndex, 0);
        compare([bar.queueButton.checked, bar.lyricsButton.checked, bar.contextButton.checked], [false, false, true]);

        bar.queueButton.activate();
        wait(0);
        compare(shell.activeContextTab, "queue");
        compare(panel.visible, true);
        compare(panel.tabs.currentKey, "queue");
        compare([bar.queueButton.checked, bar.lyricsButton.checked, bar.contextButton.checked], [true, false, false]);

        panel.playbackState.playQueueIndex(1);
        compare(f.controller.playbackQueue.playAtCalls, 1);
        compare(f.controller.playbackQueue.currentIndex, 1);
        compare(panel.playbackState.queueTracks[1].title, "Track Two");

        panel.tabs.select("details");
        wait(0);
        compare(panel.activeTab, "details");
        compare([bar.queueButton.checked, bar.lyricsButton.checked, bar.contextButton.checked], [false, false, true]);
        compare(panel.detailsTitle.text, "Track One");
        compare(panel.detailsArtist.text, "ABBA");
        compare(panel.detailsAlbum.text, "Gold");
        compare(panel.detailsSource.text, "Gold");
        compare(panel.detailsOutputMode.text, "Bit-perfect");

        bar.lyricsButton.activate();
        wait(0);
        compare(panel.activeTab, "lyrics");
        compare([bar.queueButton.checked, bar.lyricsButton.checked, bar.contextButton.checked], [false, true, false]);
        compare(panel.playbackState.hasLyrics, true);
        compare(panel.playbackState.activeLyricIndex, 1);
        compare(panel.lyricsScroll.visible, true);
        compare(panel.lyricsEmptyState.visible, false);
        compare(panel.lyricsErrorState.visible, false);

        f.controller.lyricsModel.state = "error";
        f.controller.lyricsModel.errorMessage = "Lyrics service unavailable";
        wait(0);
        compare(panel.lyricsErrorState.visible, true);
        compare(panel.lyricsScroll.visible, false);
        panel.lyricsErrorState.retryButton.activate();
        compare(f.controller.lyricsModel.reloadCount, 1);

        f.controller.lyricsModel.state = "loading";
        wait(0);
        compare(panel.lyricsLoadingIndicator.visible, true);
        compare(panel.lyricsErrorState.visible, false);

        f.controller.lyricsModel.state = "ready";
        f.controller.lyricsModel.lines = [];
        f.controller.lyricsModel.plainLyrics = "";
        wait(0);
        compare(panel.lyricsEmptyState.visible, true);

        panel.closeButton.activate();
        wait(0);
        compare(shell.contextPanelOpen, false);
        compare(panel.visible, false);
        compare([bar.queueButton.checked, bar.lyricsButton.checked, bar.contextButton.checked], [false, false, false]);
        bar.contextButton.activate();
        wait(0);
        compare(shell.contextPanelOpen, true);
        compare(panel.visible, true);
    }

    function test_now_playing_bar_transport_progress_and_volume() {
        const f = createShell();
        const shell = f.shell;
        const bar = shell.nowPlayingBar;
        const engine = f.controller.musicEngine;
        compare(bar.height, DesktopTheme.layout.nowPlayingBarHeight);
        const progressTopLeft = bar.progressSlider.mapToItem(bar, 0, 0);
        verify(progressTopLeft.y >= 0);
        verify(progressTopLeft.y + bar.progressSlider.height <= bar.height);
        compare(bar.playbackState.playing, true);
        compare(bar.progressSlider.value, 30);
        compare(bar.progressSlider.to, 200);
        compare(Math.round(bar.volumeSlider.value * 100), 80);

        bar.playPauseButton.activate();
        wait(0);
        compare(engine.toggleCount, 1);
        compare(engine.paused, true);
        compare(bar.playbackState.playing, false);
        bar.playPauseButton.activate();
        compare(engine.toggleCount, 2);
        compare(engine.paused, false);

        bar.nextButton.activate();
        compare(engine.nextCount, 1);
        bar.previousButton.activate();
        compare(engine.previousCount, 1);

        engine.position = 45;
        wait(0);
        compare(bar.progressSlider.value, 45);
        compare(bar.positionLabel.text, "0:45");
        compare(bar.durationLabel.text, "3:20");

        // Less than a pixel is not worth drawing the window again, and each pixel shows the exact position.
        const pixel = 200 / (bar.progressSlider.width * Screen.devicePixelRatio);
        engine.position = 45 + pixel * 0.6;
        compare(bar.progressSlider.value, 45);
        engine.position = 45 + pixel * 1.2;
        compare(bar.progressSlider.value, 45 + pixel * 1.2);
        // The keys step from what is shown.
        engine.position = 45;
        engine.position = 45 + pixel * 0.6;
        bar.progressSlider.control.forceActiveFocus(Qt.TabFocusReason);
        compare(bar.progressSlider.value, 45 + pixel * 0.6);
        engine.position = 45 + pixel * 0.8;
        keyClick(Qt.Key_Right);
        compare(engine.seekCount, 1);
        verify(engine.lastSeek > 45 + pixel * 0.8, "Right never goes back.");
        shell.focusInitial();
        // Two moves of more than a pixel, however wide one is.
        engine.position = 50;
        engine.position = 45;
        engine.position = 45 + pixel * 1.2;
        // Nothing moves below a film, and all is right again after it.
        shell.enabled = false;
        engine.position = 90;
        compare(bar.progressSlider.value, 45 + pixel * 1.2);
        shell.enabled = true;
        compare(bar.progressSlider.value, 90);
        engine.position = 0;
        compare(bar.progressSlider.value, 0);
        engine.position = 45;
        bar.seekTo(120);
        compare(engine.seekCount, 2);
        compare(engine.lastSeek, 120);

        bar.volumeButton.activate();
        compare(engine.muted, true);
        compare(engine.volumeCalls, 0);
        compare(bar.playbackState.muted, true);
        bar.volumeButton.activate();
        compare(engine.muted, false);
        compare(bar.playbackState.muted, false);
        bar.setVolume(0.5);
        compare(engine.volumeCalls, 1);
        compare(engine.lastVolume, 0.5);
        compare(bar.playbackState.volume, 0.5);

        verify(bar.queueButton !== null);
        verify(bar.lyricsButton !== null);
        verify(bar.fullscreenButton !== null);
    }

    function test_now_playing_bar_shuffle_repeat_reconnecting_and_errors() {
        const f = createShell();
        const bar = f.shell.nowPlayingBar;
        const engine = f.controller.musicEngine;
        const shuffle = findChild(bar, "desktopShuffleButton");
        const repeat = findChild(bar, "desktopRepeatButton");
        const artist = findChild(bar, "nowPlayingArtist");
        compare(shuffle.checked, false);
        shuffle.activate();
        compare(engine.shuffle, true);
        compare(shuffle.checked, true);
        compare(shuffle.tooltip, "Shuffle: on");

        compare(repeat.checked, false);
        repeat.activate();
        compare(repeat.checked, true);
        compare(repeat.iconName, "repeat");
        repeat.activate();
        compare(repeat.iconName, "repeat-one");
        repeat.activate();
        compare(repeat.checked, false);

        // A track that loads is shown as playing; one that failed or ended is not.
        engine.state = "loading";
        compare(bar.playbackState.playing, true);
        engine.recovering = true;
        compare(bar.positionLabel.text, "Reconnecting…");
        tryVerify(function() { return bar.positionLabel.width >= bar.positionLabel.implicitWidth; });
        engine.recovering = false;
        compare(bar.positionLabel.text, "0:30");
        engine.errorMessage = "The track could not be played.";
        engine.state = "error";
        compare(bar.playbackState.playing, false);
        compare(artist.text, "The track could not be played.");
        engine.state = "idle";
        compare(bar.playbackState.playing, false);
        compare(artist.text, "ABBA");
    }

    function test_toasts_and_shortcut_hooks() {
        const f = createShell();
        const shell = f.shell;
        shell.notify("Saved to playlist", "success");
        wait(0);
        compare(shell.toasts.count, 1);
        compare(shell.toasts.toastModel.get(0).toastText, "Saved to playlist");
        compare(shell.toasts.toastModel.get(0).toastKind, "success");
        shell.notify("", "info");
        compare(shell.toasts.count, 1);
        shell.toasts.dismissAt(0);
        compare(shell.toasts.count, 0);

        DesktopToasts.success("Added to the party.");
        DesktopToasts.refused({ error: "Too many requests. Try again in 5 seconds.", code: "rate_limited" });
        compare(shell.toasts.count, 2);
        compare(shell.toasts.toastModel.get(0).toastKind, "success");
        compare(shell.toasts.toastModel.get(1).toastText, "Too many requests. Try again in 5 seconds.");
        compare(shell.toasts.toastModel.get(1).toastKind, "error");
        shell.toasts.clear();
        // The answer belongs to the account that has since signed out.
        DesktopToasts.refused({ error: "The account changed.", code: "account_changed" });
        compare(shell.toasts.count, 0);

        compare(shell.shortcutsOverlay, null);
        shell.openShortcutsHelp();
        wait(0);
        compare(shell.shortcutsOpen, true);
        verify(shell.shortcutsOverlay.visible);
        shell.shortcutsOverlay.closeButton.activate();
        wait(0);
        compare(shell.shortcutsOpen, false);

        shell.toggleSidebar();
        compare(shell.sidebar.collapsed, true);
        shell.toggleSidebar();
        compare(shell.sidebar.collapsed, false);
        shell.toggleContextPanel();
        compare(shell.contextPanelOpen, false);
        shell.toggleContextPanel();
        compare(shell.contextPanelOpen, true);
    }

    Component {
        id: fakeDownloadsComponent
        QtObject {
            signal actionFailed(string message)
            signal progressDropped(string videoPublicId)
        }
    }

    function test_failures_of_the_download_service_show_on_every_page() {
        const shell = createShell().shell;
        const downloads = createTemporaryObject(fakeDownloadsComponent, testCase);
        shell.downloads = downloads;
        downloads.actionFailed("The folder cannot be written to.");
        downloads.progressDropped("video-1");
        compare(shell.toasts.count, 2);
        compare(shell.toasts.toastModel.get(0).toastText, "The folder cannot be written to.");
        compare(shell.toasts.toastModel.get(0).toastKind, "error");
        compare(shell.toasts.toastModel.get(1).toastText,
                "The server no longer has a video you watched offline, so its progress was dropped.");
    }

    function test_each_toast_stays_for_its_own_duration() {
        const toasts = createShell().shell.toasts;
        toasts.toastDuration = 600;
        toasts.notify("First", "info");
        wait(400);
        toasts.notify("Second", "success");
        toasts.dismissAt(0);
        wait(350);
        compare(toasts.count, 1);
        compare(toasts.toastModel.get(0).toastText, "Second");
        tryCompare(toasts, "count", 0, 2000);
    }

    function test_an_error_stays_until_it_is_closed() {
        const toasts = createShell().shell.toasts;
        toasts.toastDuration = 100;
        toasts.notify("The server is away.", "error");
        toasts.notify("Saved", "success");
        tryCompare(toasts, "count", 1, 2000);
        wait(200);
        compare(toasts.toastModel.get(0).toastText, "The server is away.");
        toasts.notify("The server is away.", "error");
        compare(toasts.count, 1);

        // Newer messages push out the others first.
        toasts.toastDuration = 60000;
        for (let i = 0; i < 5; ++i) toasts.notify("Saved " + i, "success");
        compare(toasts.count, toasts.maxToasts);
        compare(toasts.toastModel.get(0).toastText, "The server is away.");
        findChild(toasts, "desktopToast").closeButton.activate();
        compare(toasts.toastModel.get(0).toastText, "Saved 2");
    }

    function test_only_errors_push_out_errors() {
        const toasts = createShell().shell.toasts;
        const texts = () => Array.from({ length: toasts.count }, (_, i) => toasts.toastModel.get(i).toastText);
        for (let i = 0; i < toasts.maxToasts; ++i) toasts.notify("Error " + i, "error");
        toasts.notify("Saved", "success");
        toasts.notify("Added to the queue.", "success");
        compare(texts(), ["Error 0", "Error 1", "Error 2", "Error 3", "Added to the queue."]);
        for (let i = toasts.maxToasts; i <= toasts.maxErrors; ++i) toasts.notify("Error " + i, "error");
        compare(toasts.count, toasts.maxErrors);
        compare(texts()[0], "Error 1");
    }

    function test_a_click_on_one_toast_lets_the_others_leave() {
        const shell = createShell().shell;
        const toasts = shell.toasts;
        toasts.toastDuration = 300;
        toasts.notify("First", "success");
        toasts.notify("Second", "success");
        const first = findChild(toasts, "desktopToast");
        waitForItemPolished(first.parent);
        mouseClick(first.closeButton);
        compare(toasts.count, 1);
        mouseMove(shell, 5, 5);
        tryCompare(toasts, "count", 0, 2000);
    }

    function test_the_toasts_belong_to_the_account_that_saw_them() {
        const shell = createShell().shell;
        const downloads = createTemporaryObject(fakeDownloadsComponent, testCase);
        shell.downloads = downloads;
        shell.notify("Could not save.", "error");
        shell.visible = false;
        downloads.actionFailed("The folder cannot be written to.");
        compare(shell.toasts.count, 1);
        shell.loadAccount();
        shell.visible = true;
        compare(shell.toasts.count, 0);
    }

    function test_a_repeated_error_leaves_the_focus_on_it() {
        const toasts = createShell().shell.toasts;
        toasts.notify("The server is away.", "error");
        const button = findChild(toasts, "desktopToast").closeButton;
        button.forceActiveFocus();
        toasts.notify("The server is away.", "error");
        compare(toasts.count, 1);
        verify(button.activeFocus);
    }

    function test_a_toast_waits_for_the_pointer_and_the_keyboard() {
        const shell = createShell().shell;
        const toasts = shell.toasts;
        toasts.toastDuration = 300;
        toasts.notify("Saved", "success");
        const toast = findChild(toasts, "desktopToast");
        waitForItemPolished(toast.parent);
        const panel = shell.contextPanel;
        verify(toast.mapToItem(panel, 0, 0).y > panel.height / 2, "it leaves the panel's tabs free");
        mouseMove(toast, 20, 10);
        wait(500);
        compare(toasts.count, 1);
        mouseMove(shell, 5, 5);
        tryCompare(toasts, "count", 0, 2000);

        shell.focusSearch();
        tryVerify(() => shell.Window.activeFocusItem instanceof TextInput);
        const before = shell.Window.activeFocusItem;
        toasts.notify("First", "success");
        toasts.notify("Second", "success");
        keyClick(Qt.Key_F6, Qt.ShiftModifier);
        const first = findChild(toasts, "desktopToast");
        compare(shell.Window.activeFocusItem, first.closeButton);
        wait(500);
        compare(toasts.count, 2);
        keyClick(Qt.Key_Escape);
        compare(toasts.count, 1);
        keyClick(Qt.Key_Escape);
        compare(toasts.count, 0);
        compare(shell.Window.activeFocusItem, before);
    }

    function test_the_shell_leads_back_to_the_party_and_shows_what_it_played() {
        const party = {
            publicId: "friday", kind: "jam", hostUserId: "bo", controlShared: false, waitForEveryone: false,
            playbackState: "playing", revision: 1, isActive: true, roomId: null, roomName: null, stateDeadlineKind: null,
            stateDeadlineAt: null, serverTime: new Date().toISOString(), currentItem: null, queue: [],
            members: [{ publicId: "m-1", userId: "user_anna", displayName: "Anna", role: "member", state: "following", loaded: true }]
        };
        const f = createShell();
        const reads = {
            "/api/party/sessions/": [party], "/api/party/sessions/friday": party,
            "/api/party/sessions/friday/preview": { publicId: "friday", kind: "jam", hostDisplayName: "Bo", status: "member" }
        };
        const client = f.shell.client;
        client.server = {
            request: (method, path, body, query, callback) => callback(reads[path] !== undefined
                ? { ok: true, status: 200, data: { data: reads[path] } } : { ok: false, status: 404, error: "Not found" })
        };
        tryCompare(client, "current", true);
        client.followParty();
        const chip = f.shell.nowPlayingBar.partyChip;
        tryCompare(chip, "visible", true);
        verify(waitForPolish(testCase.Window.window));
        mouseClick(chip);
        tryCompare(f.shell.router, "path", "/party/friday");
        verify(!chip.visible);

        f.shell.navigate("/music/albums");
        tryCompare(chip, "visible", true);
        client.tellParty({ type: "party.notice", sessionId: "friday", notice: "party_ended" });
        tryCompare(f.shell.partyPresence.recapDialog, "opened", true);
        compare(f.shell.router.path, "/music/albums");
        verify(!chip.visible);
        f.shell.partyPresence.recapDialog.close();
    }
}
