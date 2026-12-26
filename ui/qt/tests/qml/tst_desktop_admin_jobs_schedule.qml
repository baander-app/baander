import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** Ranges, figures and schedules of the job, activity and scheduler tabs. */
TestCase {
    id: testCase
    name: "DesktopAdminJobsSchedule"
    when: windowShown
    width: 1280
    height: 900

    readonly property real hour: 3600000

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: overview; AdminOverviewPage {} }
    Component { id: analytics; AdminAnalyticsPage {} }

    function open(component, route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = routes || {}
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const page = createTemporaryObject(component, testCase.Window.window.contentItem,
                                           { client: client, auth: server.superAdmin, router: router, width: 1280, height: 900 })
        tryVerify(() => server.requests.length > 0)
        return { server: server, client: client, page: page, router: router }
    }

    function texts(item, name) {
        const own = item.objectName === name ? [item] : []
        return Array.from(item.children).reduce((found, child) => found.concat(texts(child, name)), own)
    }

    function job(id, values) {
        return Object.assign({ jobId: id, name: "Scan " + id, status: "running", queue: "default", attempt: 1, progress: 10,
            createdAt: "2026-12-22T10:00:00Z", startedAt: "2026-12-22T10:00:00Z", finishedAt: "2026-12-22T10:01:05Z" }, values)
    }

    function test_a_preset_requests_its_hours_data() {
        return [{ tag: "1", hours: 1 }, { tag: "24", hours: 24 }, { tag: "720", hours: 720 }]
    }

    function test_a_preset_requests_its_hours(row) {
        const { server, page } = open(overview, "/admin?tab=jobs")
        const reads = ["summary", "timing", "failures"].map(name => "/api/monitor/analytics/" + name)
        const button = findChild(page, "rangePreset-" + row.hours)
        server.requests = []
        button.activate()
        for (const path of reads) {
            tryVerify(() => server.reads(path) === 1)
            const query = server.last("GET", path).query
            compare(Date.parse(query.to) - Date.parse(query.from), row.hours * testCase.hour)
            verify(Math.abs(Date.now() - Date.parse(query.to)) < 5000)
        }
        compare(button.checked, true)
        findChild(page, "jobsAnalyticsFrom").text = "2026-12-01T00:00:00Z"
        findChild(page, "jobsAnalyticsApply").activate()
        compare(button.checked, false)
        tryVerify(() => server.last("GET", reads[0]).query.from === "2026-12-01T00:00:00Z")
    }

    function test_an_activity_preset_requests_its_days() {
        const { server, page } = open(analytics, "/admin/analytics?tab=activity")
        findChild(page, "rangePreset-168").activate()
        const last = () => server.last("GET", "/api/admin/activity/top-tracks")
        tryVerify(() => last() !== null && last().query.from === findChild(page, "activityFrom").text)
        const query = last().query
        compare(Date.parse(query.to) - Date.parse(query.from), 7 * 24 * testCase.hour)
        verify(/^\d{4}-\d\d-\d\d$/.test(query.from))
    }

    function test_the_charts_show_the_shares() {
        const { page } = open(overview, "/admin?tab=jobs", {
            "/api/monitor/status": { counts: { queued: 2, running: 1, finished: 9, failed: 3, cancelled: 1 } },
            "/api/monitor/analytics/summary": { successRate: 0.75, throughputPerHour: 2.25, statusCounts: { failed: 3, finished: 9, cancelled: 0 } },
            "/api/monitor/analytics/timing": { executionTimes: [{ name: "Scan", avg: 500, median: 250, p95: 1000 }], queueLatency: [] },
            "/api/monitor/analytics/failures": { retryFrequency: { retried: 1, total: 3, rate: 0.33 }, recentFailures: [],
                topExceptionClasses: [{ "class": "App\\Scan\\DiskGone", count: 2 }, { "class": "Timeout", count: 1 }] }
        })
        tryVerify(() => testCase.texts(page, "jobsStatusShare").length === 2)
        compare(testCase.texts(page, "jobsStatusShare").map(item => item.text), ["Finished 9 (75.0%)", "Failed 3 (25.0%)"])
        compare(findChild(page, "jobsActiveCard").value, "3")
        const bars = testCase.texts(page, "opsBar")
        compare(bars.map(bar => bar.label + " " + bar.valueText), ["P95 1.0s", "Median 250ms", "Average 500ms", "DiskGone 2", "Timeout 1"])
        compare(bars.map(bar => bar.fraction), [1, 0.25, 0.5, 1, 0.5])
        verify(!findChild(page, "jobsNoData").visible)
    }

    function test_an_empty_range_says_so() {
        const { page } = open(overview, "/admin?tab=jobs", {
            "/api/monitor/analytics/summary": { successRate: 0, throughputPerHour: 0, statusCounts: {} }
        })
        tryVerify(() => findChild(page, "jobsNoData").visible)
    }

    function test_the_list_grows_and_stays_current() {
        const all = Array.from({ length: 60 }, (_, index) => job("job-" + index))
        const { client, page } = open(overview, "/admin?tab=jobs", {
            "/api/monitor/jobs": query => {
                const end = Number(query.cursor || 0) + query.limit
                return { items: all.slice(end - query.limit, end), next_cursor: String(end), has_next_page: end < all.length }
            }
        })
        const tab = page.tabLoader.item
        tryCompare(tab.jobs, "length", 25)
        verify(findChild(page, "jobRow-job-0").subtitle.indexOf("1m 5s") > 0)
        const row = findChild(page, "jobRow-job-3")
        row.forceActiveFocus()
        findChild(page, "jobsLoadMore").activate()
        tryVerify(() => tab.jobs.length === 50)
        verify(row.activeFocus)
        all[3] = job("job-3", { status: "finished", progress: null })
        client.change(["admin-jobs"])
        tryVerify(() => row.subtitle.indexOf("finished") === 0)
        verify(row.activeFocus)
        compare(tab.jobs.length, 50)
    }

    function test_an_expression_is_described_data() {
        return [
            { tag: "* * * * *", text: "Runs every minute" },
            { tag: "*/20 * * * *", text: "Runs every 20 minutes" },
            { tag: "0 */4 * * *", text: "Runs every 4 hours" },
            { tag: "0 6 * * *", text: "Runs daily at 06:00" },
            { tag: "0 3 * * 1", text: "Runs every Monday at 03:00" },
            { tag: "30 22 * * 7", text: "Runs every Sunday at 22:30" },
            { tag: "5 4 12 * *", text: "Runs on day 12 of every month at 04:05" },
            { tag: "0 0 1 * *", text: "Runs on the 1st of every month at 00:00" },
            { tag: "0 3 * 6 1", text: "0 3 * 6 1" },
            { tag: "0 9-17 * * 1-5", text: "0 9-17 * * 1-5" }
        ]
    }

    function test_an_expression_is_described(row) {
        const { page } = open(overview, "/admin?tab=scheduler")
        findChild(page, "schedulerCreateButton").activate()
        const schedule = findChild(page, "schedulerFormExpression")
        schedule.text = row.tag
        compare(findChild(schedule, "cronDescription").text, row.text)
    }

    function test_a_preset_fills_the_fields() {
        const { page, server } = open(overview, "/admin?tab=scheduler", {
            "/api/admin/scheduler/jobs/commands": { messenger: { "app:lyrics:fetch": { description: "Fetch lyrics",
                parameters: { limit: { type: "integer", required: false, description: "Songs per run" } } } }, console: {} }
        })
        tryVerify(() => page.tabLoader.item.commandsData !== null)
        findChild(page, "schedulerCreateButton").activate()
        const schedule = findChild(page, "schedulerFormExpression")
        findChild(schedule, "cronPreset-0 0 * * 1").activate()
        findChild(schedule, "cronModes").select("custom")
        compare(["minute", "hour", "day", "month", "weekday"].map(name => findChild(schedule, "cronField-" + name).text),
                ["0", "0", "*", "*", "1"])
        findChild(schedule, "cronField-hour").text = "3"
        compare(schedule.text, "0 3 * * 1")
        compare(findChild(schedule, "cronDescription").text, "Runs every Monday at 03:00")
        findChild(schedule, "cronField-weekday").text = ""
        compare(schedule.text, "0 3 * * *")
        findChild(page, "schedulerFormName").text = "Nightly"
        findChild(page, "schedulerFormCommand").selectIndex(1)
        findChild(page, "schedulerFormSave").activate()
        tryVerify(() => server.calls("POST", "/api/admin/scheduler/jobs").length === 1)
        compare(server.last("POST", "/api/admin/scheduler/jobs").body.expression, "0 3 * * *")
    }

    function test_an_open_form_holds_the_read() {
        const { page, server, client } = open(overview, "/admin?tab=scheduler")
        const path = "/api/admin/scheduler/jobs"
        tryVerify(() => server.reads(path) === 1)
        findChild(page, "schedulerCreateButton").activate()
        client.change(["admin-jobs"])
        wait(700)
        compare(server.reads(path), 1)
        findChild(page, "schedulerFormCancel").activate()
        tryVerify(() => server.reads(path) === 2)
    }

    /** Opens the form with the button and returns the name field, which has the focus then. */
    function openForm(page, button) {
        findChild(page, button).forceActiveFocus()
        keyClick(Qt.Key_Return)
        const name = findChild(page, "schedulerFormName")
        tryVerify(() => name.activeFocus)
        const place = name.mapToItem(page, 0, 0)
        verify(place.y >= 0 && place.y + name.height <= page.height, "the form is out of sight")
        return name
    }

    function test_escape_closes_the_form_and_return_saves_it_once() {
        const path = "/api/admin/scheduler/jobs"
        const saved = { publicId: "s1", name: "Nightly", expression: "0 3 * * *", jobType: "messenger", command: "app:run", status: "active", parameters: {} }
        const { page, server } = open(overview, "/admin?tab=scheduler", {
            [path]: [saved], [path + "/s1"]: saved, ["POST " + path]: saved, ["PUT " + path + "/s1"]: saved,
            [path + "/commands"]: { messenger: { "app:run": { description: "Run", parameters: { limit: { type: "integer", required: false } } } }, console: {} }
        })
        const tab = page.tabLoader.item
        tryVerify(() => tab.commandsData !== null && tab.jobs.length === 1)
        const create = findChild(page, "schedulerCreateButton")
        openForm(page, "schedulerCreateButton")
        keyClick(Qt.Key_Escape)
        verify(!tab.formOpen)
        verify(create.activeFocus)

        openForm(page, "schedulerCreateButton").text = "Nightly"
        const schedule = findChild(page, "schedulerFormExpression")
        findChild(schedule, "cronModes").select("custom")
        findChild(schedule, "cronField-hour").text = "3"
        findChild(page, "schedulerFormCommand").selectIndex(1)
        server.hold = true
        for (const field of [findChild(schedule, "cronField-hour"), findChild(page, "schedulerFormDescription")]) {
            field.focusInput()
            keyClick(Qt.Key_Return)
            verify(tab.formSaving)
        }
        // What is on its way is not taken back.
        keyClick(Qt.Key_Escape)
        verify(tab.formOpen)
        tryVerify(() => server.held.length > 0)
        server.release()
        tryVerify(() => !tab.formOpen)
        compare(server.calls("POST", path).length, 1)
        verify(create.activeFocus)

        tryVerify(() => findChild(page, "schedulerEditButton").visible)
        openForm(page, "schedulerEditButton")
        keyClick(Qt.Key_Escape)
        verify(findChild(page, "schedulerEditButton").activeFocus)
    }
}
