import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** Every tab for the operation of the server reads again what changed on it, and keeps what it shows meanwhile. */
TestCase {
    id: testCase
    name: "DesktopAdminOpsLive"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: overview; AdminOverviewPage {} }
    Component { id: media; AdminMediaPage {} }
    Component { id: analytics; AdminAnalyticsPage {} }
    Component { id: settings; AdminSettingsPage {} }
    Component { id: radio; AdminRadioPage {} }
    Component { id: parties; AdminPartiesPage {} }

    function open(component, route, routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes || {} })
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(component, testCase.Window.window.contentItem,
                                           { client: client, auth: server.superAdmin, router: router })
        return { server: server, client: client, page: page, router: router }
    }

    function test_a_read_follows_its_family_data() {
        const rows = []
        const add = (component, route, path, family) => rows.push({ tag: route + " " + path, component: component,
            route: route, path: path, family: family })
        add(overview, "/admin", "/api/debug/stats", "admin-runtime")
        add(overview, "/admin", "/api/monitor/status", "admin-jobs")
        add(overview, "/admin", "/api/transcode/sessions/", "admin-media")
        add(overview, "/admin", "/api/admin/media/storage-stats", "admin-media")
        add(overview, "/admin", "/api/admin/recommendations/freshness", "admin-metadata")
        add(overview, "/admin", "/api/notifications/", "admin-alerts")
        add(overview, "/admin?tab=rate-limits", "/api/monitor/rate-limiters", "admin-security")
        add(overview, "/admin?tab=diagnostics", "/api/debug/stats", "admin-runtime")
        add(overview, "/admin?tab=diagnostics", "/api/debug/coroutines", "admin-runtime")
        add(overview, "/admin?tab=diagnostics", "/api/debug/workers", "admin-runtime")
        add(overview, "/admin?tab=diagnostics", "/api/debug/spans", "admin-runtime")
        add(overview, "/admin?tab=jobs", "/api/monitor/status", "admin-jobs")
        add(overview, "/admin?tab=jobs", "/api/monitor/jobs", "admin-jobs")
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/summary", "admin-jobs")
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/timing", "admin-jobs")
        add(overview, "/admin?tab=jobs", "/api/monitor/analytics/failures", "admin-jobs")
        add(overview, "/admin?tab=jobs", "/api/monitor/transport/status", "admin-jobs")
        add(overview, "/admin?tab=scheduler", "/api/admin/scheduler/jobs", "admin-jobs")
        add(analytics, "/admin/analytics", "/api/admin/activity/summary", "activity")
        add(analytics, "/admin/analytics", "/api/admin/activity/engagement", "activity")
        add(analytics, "/admin/analytics", "/api/admin/activity/top-tracks", "activity")
        add(analytics, "/admin/analytics", "/api/admin/activity/top-artists", "activity")
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/coverage", "admin-metadata")
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/source-quality", "admin-metadata")
        add(analytics, "/admin/analytics?tab=recommendations", "/api/admin/recommendations/jobs", "admin-metadata")
        add(settings, "/admin/settings", "/api/admin/settings", "admin-settings")
        add(settings, "/admin/settings?tab=config-health", "/api/debug/config-check", "admin-runtime")
        add(media, "/admin/media?tab=transcode", "/api/transcode/sessions/", "admin-media")
        add(media, "/admin/media?tab=storage", "/api/admin/media/storage-stats", "admin-media")
        add(media, "/admin/media?tab=downloads", "/api/admin/downloads", "admin-media")
        add(radio, "/admin/radio", "/api/radio/stations", "radio")
        add(radio, "/admin/radio", "/api/radio/countries", "radio")
        add(parties, "/admin/parties", "/api/admin/parties", "admin-runtime")
        add(parties, "/admin/parties", "/api/admin/party-rooms", "admin-runtime")
        return rows
    }

    function test_a_read_follows_its_family(row) {
        const { server, client } = open(row.component, row.route)
        tryVerify(() => server.reads(row.path) === 1)
        client.change(["playlists"])
        wait(700)
        compare(server.reads(row.path), 1)
        client.change([row.family])
        tryVerify(() => server.reads(row.path) === 2)
    }

    function test_a_page_loads_only_the_tab_of_its_route_data() {
        return [
            { tag: "overview", component: overview, route: "/admin?tab=rate-limits", other: "/api/debug/stats" },
            { tag: "media", component: media, route: "/admin/media?tab=storage", other: "/api/transcode/sessions/" },
            { tag: "analytics", component: analytics, route: "/admin/analytics?tab=recommendations", other: "/api/admin/activity" },
            { tag: "settings", component: settings, route: "/admin/settings?tab=config-health", other: "/api/admin/settings" }
        ]
    }

    function test_a_page_loads_only_the_tab_of_its_route(row) {
        const { server, router } = open(row.component, row.route)
        tryVerify(() => server.requests.length > 0)
        wait(50)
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
        tryVerify(() => server.reads("/api/admin/media/storage-stats") === 1)
        server.hold = true
        findChild(page, "mediaCheckMissing").activate()
        tryCompare(server.held, "length", 1)
        page.selectTab("transcode")
        wait(0)
        server.release()
        wait(50)
    }

    function test_a_refresh_keeps_the_focus_of_a_row() {
        const row = id => ({ id: id, userId: "u", userName: "Astrid", title: id, device: "d", state: "ready", sizeBytes: 1, ageSeconds: 1 })
        const { server, client, page } = open(media, "/admin/media?tab=downloads", { "/api/admin/downloads": [row("one"), row("two")] })
        tryVerify(() => findChild(page, "downloadDiscard-two") !== null)
        const button = findChild(page, "downloadDiscard-two")
        button.forceActiveFocus()
        server.routes = { "/api/admin/downloads": [row("two"), row("three")] }
        client.change(["admin-media"])
        tryVerify(() => findChild(page, "downloadDiscard-three") !== null)
        verify(button.activeFocus)
        verify(findChild(page, "downloadDiscard-one") === null)
    }

    function test_an_unsaved_setting_holds_the_read() {
        const path = "/api/admin/settings"
        const setting = value => [{ key: "scan.limit", value: value, isExplicit: true, storedValueValid: true }]
        const { server, client, page } = open(settings, "/admin/settings", {
            "/api/admin/settings/definitions": [{ key: "scan.limit", label: "Scan limit", type: "integer", scope: "system", group: "Scan", default: 1 }],
            "/api/admin/settings": setting(4)
        })
        tryVerify(() => findChild(page, "settingInput-scan.limit") !== null)
        const field = findChild(page, "settingInput-scan.limit")
        tryCompare(field, "text", "4")
        field.text = "7"
        server.routes = Object.assign({}, server.routes, { "/api/admin/settings": setting(5), "PATCH /api/admin/settings": setting(7) })
        client.change(["admin-settings"])
        wait(700)
        compare(field.text, "7")
        compare(server.reads(path), 1)
        server.routes = Object.assign({}, server.routes, { "/api/admin/settings": setting(9) })
        findChild(page, "settingSave-scan.limit").activate()
        tryCompare(field, "text", "9")
        compare(server.last("PATCH", path).body.settings["scan.limit"], 7)
    }
}
