import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell

/** The library pages read again what changed on the server. */
TestCase {
    id: testCase
    name: "DesktopAdminLive"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: library; AdminLibraryPage {} }
    Component { id: detail; AdminLibraryDetailPage { params: ({ id: "lib1" }) } }

    readonly property var tvLibrary: ({
        "/api/libraries/lib1": { publicId: "lib1", name: "Shows", type: "tv_show", slug: "shows", scanStatus: null },
        "/api/admin/video-matches/libraries/lib1/provider-order": { providers: ["tmdb", "tvdb", "local"] },
        "/api/admin/library/lib1/intro-analysis": { enabled: true, seasons: [{ seasonId: "s1", seriesTitle: "Show", seasonNumber: 1 }] },
        "/api/admin/library/lib1/season/s1/intro": { episodes: [{ episodeId: "e1", placementId: "p1", episodeNumber: 1, episodeTitle: "Pilot",
            filePath: "/tv/pilot.mkv", noIntro: false, startSeconds: 10, endSeconds: 40, source: "chapter" }] }
    })

    function open(component, route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = routes || {}
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(component, testCase.Window.window.contentItem,
                                           { api: server, auth: server.superAdmin, router: router })
        server.watch(page)
        return { server: server, page: page, router: router }
    }

    function readers(item, family, interval) {
        const own = item.families !== undefined && item.families.indexOf(family) >= 0 && item.sampleInterval === interval ? 1 : 0
        return Array.from(item.children).reduce((sum, child) => sum + readers(child, family, interval), own)
    }

    function test_a_read_follows_its_family_data() {
        const rows = []
        const add = (component, route, path, family, interval) => rows.push({ tag: route + " " + path, component: component,
            route: route, path: path, family: family, interval: interval, routes: component === detail ? tvLibrary : {} })
        for (const tab of ["metadata", "lyrics"])
            add(library, "/admin/library?tab=" + tab, "/api/admin/" + tab + "/sync-status", "admin-metadata", 30000)
        add(library, "/admin/library?tab=metadata", "/api/admin/metadata/providers", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/admin/metadata/match/reviews", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/admin/video-matches/reviews", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/libraries", "libraries", 0)
        add(library, "/admin/library?tab=genres", "/api/genres/", "admin-metadata", 0)
        add(library, "/admin/library?tab=lyrics", "/api/admin/lyrics/coverage", "admin-metadata", 30000)
        add(library, "/admin/library", "/api/libraries", "libraries", 0)
        add(detail, "/admin/library/lib1", "/api/libraries/lib1", "libraries", 0)
        add(detail, "/admin/library/lib1", "/api/libraries/lib1/stats", "libraries", 0)
        add(detail, "/admin/library/lib1", "/api/admin/video-matches/libraries/lib1/provider-order", "admin-metadata", 0)
        add(detail, "/admin/library/lib1", "/api/admin/metadata/providers", "admin-metadata", 0)
        add(detail, "/admin/library/lib1", "/api/admin/library/lib1/intro-analysis", "catalog", 5000)
        add(detail, "/admin/library/lib1", "/api/admin/library/lib1/season/s1/intro", "catalog", 5000)
        return rows
    }

    function test_a_read_follows_its_family(row) {
        const { server, page } = open(row.component, row.route, row.routes)
        tryVerify(() => server.reads(row.path) === 1)
        server.live.changed(["playlists"])
        wait(250)
        compare(server.reads(row.path), 1)
        server.live.changed([row.family])
        tryVerify(() => server.reads(row.path) === 2)
        verify(readers(page, row.family, row.interval) > 0, "a read of " + row.family + " every " + row.interval + " ms")
    }

    function test_a_page_loads_only_the_tab_of_its_route_data() {
        return [
            { tag: "library", component: library, route: "/admin/library?tab=lyrics", other: "/api/libraries" }
        ]
    }

    function test_a_page_loads_only_the_tab_of_its_route(row) {
        const { server, router } = open(row.component, row.route)
        tryVerify(() => server.requests.length > 0)
        const shown = server.requests.length
        // The route view keeps the page until its next event, so the page sees the route that leaves it.
        router.navigate("/music")
        wait(50)
        compare(server.requests.filter(request => request.path.indexOf(row.other) === 0).length, 0)
        compare(server.requests.length, shown)
    }

    function test_an_unsaved_provider_order_holds_the_read() {
        const path = "/api/admin/video-matches/libraries/lib1/provider-order"
        const { server, page } = open(detail, "/admin/library/lib1", tvLibrary)
        const panel = page.videoSettingsPanel
        tryVerify(() => panel.order.length === 3)
        panel.move(0, 1)
        server.live.changed(["admin-metadata"])
        wait(250)
        compare(server.reads(path), 1)
        compare(panel.order, ["tvdb", "tmdb", "local"])
        server.routes = Object.assign({}, server.routes, { [path]: { providers: ["local", "tmdb", "tvdb"] } })
        panel.resetOrder()
        tryVerify(() => panel.order[0] === "local")
        verify(!panel.changed)
    }

    function test_a_refused_intro_correction_shows_the_saved_values() {
        const path = "/api/admin/library/lib1/season/s1/intro"
        const { server, page } = open(detail, "/admin/library/lib1", tvLibrary)
        const panel = page.introAnalysisPanel
        tryVerify(() => panel.episodes.length === 1)
        panel.openCorrection(panel.episodes[0])
        panel.editStart = "2"
        const saved = Object.assign({}, panel.episodes[0], { startSeconds: 12, endSeconds: 44, source: "manual" })
        server.routes = Object.assign({}, server.routes, { [path]: { episodes: [saved] },
            ["PUT " + path + "/e1/placements/p1"]: server.refusal(409, "Changed by another administrator") })
        panel.submitCorrection()
        tryCompare(panel, "editStart", "12")
        compare(panel.editEnd, "44")
        compare(panel.correctError, "Changed by another administrator")
        server.routes = Object.assign({}, server.routes, { [path]: { episodes: [] } })
        panel.submitCorrection()
        tryVerify(() => panel.correctError.indexOf("no longer linked") > 0)
        verify(!panel.correctionDialog.confirmButton.enabled)
    }
}
