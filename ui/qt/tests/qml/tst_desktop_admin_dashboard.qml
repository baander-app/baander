import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The dashboard of the administration: recent alerts, the way from a card to its page, and live figures. */
TestCase {
    id: testCase
    name: "DesktopAdminDashboard"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: pageComponent; AdminOverviewPage {} }

    function makeServer() {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = {
            "/api/debug/stats": { workers: [{ process: { uptime: 3660 }, memory: { usage: 64, peak: 128 } }], redis: { connected: true } },
            "/api/monitor/status": { counts: { queued: 2, failed: 1 }, running: [] },
            "/api/transcode/sessions/": [],
            "/api/admin/recommendations/freshness": { avg_age_seconds: 3600 },
            "/api/admin/media/storage-stats": { totalImages: 10, totalSize: 1048576 },
            "/api/notifications/": [
                { publicId: "alert-1", category: "admin_operations", eventType: "storage.low", title: "Storage is low", createdAt: new Date().toISOString() },
                { publicId: "alert-2", category: "admin_operations", eventType: "worker.lost", title: "", createdAt: "2026-12-01T10:00:00Z" }
            ]
        }
        return server
    }

    function openPage(server, auth) {
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const router = createTemporaryObject(routerComponent, testCase, { route: "/admin", entries: ["/admin"] })
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem,
                                           { client: client, auth: auth || server.superAdmin, router: router })
        tryVerify(() => page.tabLoader.item !== null)
        waitForRendering(page)
        return page
    }

    function alertTitles(dashboard) {
        const titles = []
        const visit = item => {
            if (item.objectName === "dashboardAlert") titles.push(item.title)
            for (const child of item.children) visit(child)
        }
        visit(findChild(dashboard, "dashboardAlertsCard"))
        return titles
    }

    function test_recent_alerts_name_the_event_when_they_have_no_title() {
        const server = makeServer()
        const dashboard = openPage(server).tabLoader.item
        tryVerify(() => alertTitles(dashboard).join() === "Storage is low,worker.lost")
        compare(server.last("GET", "/api/notifications/").query, { category: "admin_operations", limit: 10 })
    }

    function test_a_new_alert_appears_without_a_refresh() {
        const server = makeServer()
        const page = openPage(server)
        const dashboard = page.tabLoader.item
        tryVerify(() => alertTitles(dashboard).length === 2)
        server.routes = Object.assign({}, server.routes, { "/api/notifications/": [{ publicId: "alert-3", title: "Queue stopped", createdAt: "2026-12-20T10:00:00Z" }] })
        page.client.change(["admin-alerts"])
        tryVerify(() => alertTitles(dashboard).join() === "Queue stopped")
    }

    function test_a_card_opens_its_page_data() {
        return [
            { tag: "uptime", card: "dashboardUptimeCard", route: "/admin?tab=diagnostics" },
            { tag: "memory", card: "dashboardMemoryCard", route: "/admin?tab=diagnostics" },
            { tag: "redis", card: "dashboardRedisCard", route: "/admin?tab=diagnostics" },
            { tag: "jobs", card: "dashboardJobsCard", route: "/admin?tab=jobs" },
            { tag: "transcodes", card: "dashboardFailedTranscodeCard", route: "/admin/media?tab=transcode" },
            { tag: "recommendations", card: "dashboardRecommendationsCard", route: "/admin/analytics?tab=recommendations" },
            { tag: "storage", card: "dashboardStorageCard", route: "/admin/media" }
        ]
    }

    function test_a_card_opens_its_page(data) {
        const page = openPage(makeServer())
        mouseClick(findChild(page.tabLoader.item, data.card))
        compare(page.router.route, data.route)
        page.router.back()
        tryVerify(() => findChild(page.tabLoader.item, data.card) !== null)
        findChild(page.tabLoader.item, data.card).forceActiveFocus()
        keyClick(Qt.Key_Return)
        compare(page.router.route, data.route)
    }

    function test_the_runtime_cards_lead_nowhere_for_an_admin_without_diagnostics() {
        const server = makeServer()
        const page = openPage(server, server.admin)
        mouseClick(findChild(page.tabLoader.item, "dashboardUptimeCard"))
        compare(page.router.route, "/admin")
    }

    function test_the_figures_follow_the_server_and_keep_their_place_when_a_read_fails() {
        const server = makeServer()
        const page = openPage(server)
        const dashboard = page.tabLoader.item
        tryCompare(dashboard, "totalJobs", 3)
        server.routes = Object.assign({}, server.routes, { "/api/monitor/status": { counts: { queued: 5 }, running: [] } })
        page.client.change(["admin-jobs"])
        tryCompare(dashboard, "totalJobs", 5)
        server.routes = Object.assign({}, server.routes, { "/api/monitor/status": server.refusal(500, "Down") })
        const before = server.reads("/api/monitor/status")
        page.client.change(["admin-jobs"])
        tryVerify(() => server.reads("/api/monitor/status") > before)
        wait(50)
        compare(dashboard.totalJobs, 5)
        compare(dashboard.statusError, "")
    }
}
