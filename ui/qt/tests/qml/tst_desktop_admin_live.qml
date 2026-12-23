import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell

/** Every admin tab reads again what changed on the server, and keeps what it shows until the answer arrives. */
TestCase {
    id: testCase
    name: "DesktopAdminLive"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: overview; AdminOverviewPage {} }
    Component { id: media; AdminMediaPage {} }
    Component { id: analytics; AdminAnalyticsPage {} }
    Component { id: settings; AdminSettingsPage {} }
    Component { id: library; AdminLibraryPage {} }
    Component { id: radio; AdminRadioPage {} }
    Component { id: parties; AdminPartiesPage {} }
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
        add(overview, "/admin", "/api/debug/stats", "admin-runtime", 5000)
        add(overview, "/admin", "/api/monitor/status", "admin-jobs", 5000)
        add(overview, "/admin", "/api/transcode/sessions/", "admin-media", 5000)
        add(overview, "/admin", "/api/admin/media/storage-stats", "admin-media", 5000)
        add(overview, "/admin", "/api/admin/recommendations/freshness", "admin-metadata", 30000)
        add(overview, "/admin", "/api/notifications/", "admin-alerts", 0)
        add(overview, "/admin?tab=rate-limits", "/api/monitor/rate-limiters", "admin-security", 5000)
        add(overview, "/admin?tab=diagnostics", "/api/debug/stats", "admin-runtime", 5000)
        add(overview, "/admin?tab=diagnostics", "/api/debug/coroutines", "admin-runtime", 5000)
        add(overview, "/admin?tab=diagnostics", "/api/debug/workers", "admin-runtime", 5000)
        add(overview, "/admin?tab=diagnostics", "/api/debug/spans", "admin-runtime", 10000)
        add(overview, "/admin?tab=jobs", "/api/monitor/status", "admin-jobs", 5000)
        add(overview, "/admin?tab=jobs", "/api/monitor/jobs", "admin-jobs", 5000)
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/summary", "admin-jobs", 30000)
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/timing", "admin-jobs", 30000)
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/failures", "admin-jobs", 30000)
        add(overview, "/admin?tab=jobs", "/api/monitor/transport/status", "admin-jobs", 30000)
        add(overview, "/admin?tab=scheduler", "/api/admin/scheduler/jobs", "admin-jobs", 0)
        add(analytics, "/admin/analytics", "/api/admin/activity/summary", "activity", 30000)
        add(analytics, "/admin/analytics", "/api/admin/activity/engagement", "activity", 30000)
        add(analytics, "/admin/analytics", "/api/admin/activity/top-tracks", "activity", 30000)
        add(analytics, "/admin/analytics", "/api/admin/activity/top-artists", "activity", 30000)
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/coverage", "admin-metadata", 30000)
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/source-quality", "admin-metadata", 30000)
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/jobs", "admin-metadata", 5000)
        add(settings, "/admin/settings", "/api/admin/settings", "admin-settings", 0)
        add(settings, "/admin/settings?tab=config-health", "/api/debug/config-check", "admin-runtime", 30000)
        add(media, "/admin/media?tab=transcode", "/api/transcode/sessions/", "admin-media", 5000)
        add(media, "/admin/media?tab=storage", "/api/admin/media/storage-stats", "admin-media", 5000)
        add(media, "/admin/media?tab=downloads", "/api/admin/downloads", "admin-media", 5000)
        for (const tab of ["metadata", "lyrics"])
            add(library, "/admin/library?tab=" + tab, "/api/admin/" + tab + "/sync-status", "admin-metadata", 30000)
        add(library, "/admin/library?tab=metadata", "/api/admin/metadata/providers", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/admin/metadata/match/reviews", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/admin/video-matches/reviews", "admin-metadata", 0)
        add(library, "/admin/library?tab=metadata", "/api/libraries", "libraries", 0)
        add(library, "/admin/library?tab=genres", "/api/genres/", "admin-metadata", 0)
        add(library, "/admin/library?tab=lyrics", "/api/admin/lyrics/coverage", "admin-metadata", 30000)
        add(radio, "/admin/radio", "/api/radio/stations", "radio", 0)
        add(radio, "/admin/radio", "/api/radio/countries", "radio", 0)
        add(parties, "/admin/parties", "/api/admin/parties", "admin-runtime", 5000)
        add(parties, "/admin/parties", "/api/admin/party-rooms", "admin-runtime", 5000)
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
            { tag: "overview", component: overview, route: "/admin?tab=rate-limits", other: "/api/debug/stats" },
            { tag: "media", component: media, route: "/admin/media?tab=storage", other: "/api/transcode/sessions/" },
            { tag: "analytics", component: analytics, route: "/admin/analytics?tab=recommendations", other: "/api/admin/activity" },
            { tag: "settings", component: settings, route: "/admin/settings?tab=config-health", other: "/api/admin/settings" },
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

    function test_a_tab_that_closed_ignores_the_late_answer() {
        failOnWarning(/TypeError|invalid context/)
        const { server, page } = open(media, "/admin/media?tab=storage")
        server.hold = true
        findChild(page, "mediaCheckMissing").activate()
        compare(server.held.length, 1)
        page.selectTab("transcode")
        wait(0)
        server.release()
        wait(50)
    }

    function test_a_refresh_keeps_the_focus_of_a_row() {
        const row = id => ({ id: id, userId: "u", userName: "Astrid", title: id, device: "d", state: "ready", sizeBytes: 1, ageSeconds: 1 })
        const { server, page } = open(media, "/admin/media?tab=downloads", { "/api/admin/downloads": [row("one"), row("two")] })
        tryVerify(() => findChild(page, "downloadDiscard-two") !== null)
        const button = findChild(page, "downloadDiscard-two")
        button.forceActiveFocus()
        server.routes = { "/api/admin/downloads": [row("two"), row("three")] }
        server.live.changed(["admin-media"])
        tryVerify(() => findChild(page, "downloadDiscard-three") !== null)
        verify(button.activeFocus)
        verify(findChild(page, "downloadDiscard-one") === null)
    }

    function test_an_unsaved_setting_holds_the_read() {
        const path = "/api/admin/settings"
        const setting = value => [{ key: "scan.limit", value: value, isExplicit: true, storedValueValid: true }]
        const { server, page } = open(settings, "/admin/settings", {
            "/api/admin/settings/definitions": [{ key: "scan.limit", label: "Scan limit", type: "integer", scope: "system", group: "Scan", default: 1 }],
            "/api/admin/settings": setting(4)
        })
        tryVerify(() => findChild(page, "settingInput-scan.limit") !== null)
        const field = findChild(page, "settingInput-scan.limit")
        compare(field.text, "4")
        field.text = "7"
        server.routes = Object.assign({}, server.routes, { "/api/admin/settings": setting(5), "PATCH /api/admin/settings": setting(7) })
        server.live.changed(["admin-settings"])
        wait(250)
        compare(field.text, "7")
        compare(server.reads(path), 1)
        server.routes = Object.assign({}, server.routes, { "/api/admin/settings": setting(9) })
        findChild(page, "settingSave-scan.limit").activate()
        tryCompare(field, "text", "9")
        compare(server.last("PATCH", path).body.settings["scan.limit"], 7)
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
