import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminOpsOverview"
    when: windowShown
    width: 1280
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            property var requests: []
            property var responder: null

            function request(method, path, body, query, callback) {
                const verb = String(method).toUpperCase()
                const list = requests.slice()
                list.push({ method: verb, path: String(path), body: body || ({}), query: query || ({}) })
                requests = list
                let response = null
                if (responder) response = responder(verb, String(path), body || ({}), query || ({}))
                if (!response) response = testCase.ok(null)
                Qt.callLater(function() {
                    if (typeof callback === "function") callback(response)
                })
                return list.length
            }

            function calls(method, path) {
                return requests.filter(function(request) {
                    return request.method === String(method).toUpperCase() && request.path === path
                })
            }

            function reset() { requests = [] }
        }
    }

    Component {
        id: superAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
        }
    }

    Component {
        id: adminAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: false
        }
    }

    Component {
        id: plainAuthComponent
        QtObject {
            property bool isAdmin: false
            property bool isSuperAdmin: false
        }
    }

    Component {
        id: overviewComponent
        AdminOverviewPage {}
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** A client of the server `api` that hears of changes, so a page reads its data once. */
    function clientOf(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        return client
    }

    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false }
    }

    function fail(status, message) {
        return { ok: false, status: status, data: null, error: message, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: false }
    }

    function createApi() {
        return createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
    }

    function createPage(api, auth) {
        return createTemporaryObject(overviewComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
    }

    function dashboardResponder() {
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/debug/stats")
                return testCase.ok({ data: {
                    workers: [{ worker_id: 1, pid: 123, process: { uptime: 3660, pid: 123 },
                        memory: { usage: 64, peak: 128, real: 70, real_peak: 130 },
                        coroutines: { coroutine_num: 3, coroutine_peak_num: 4 } }],
                    missing_workers: [], worker_errors: [],
                    redis: { connected: true, ping: true, db_size: 5 }
                } })
            if (method === "GET" && path === "/api/monitor/status")
                return testCase.ok({ data: {
                    counts: { queued: 2, running: 1, finished: 4, failed: 1, cancelled: 0 },
                    running: [{ jobId: "job-1", name: "Fetch lyrics", queue: "lyrics", startedAt: "2026-12-19T10:00:00Z", progress: 50 }]
                } })
            if (method === "GET" && path === "/api/transcode/sessions/")
                return testCase.ok({ data: [
                    { publicId: "sess-1", state: "active", priority: "high", videoId: "video1234567890", currentSegmentIndex: 2, updatedAt: "2026-12-19T10:10:00Z" },
                    { publicId: "sess-2", state: "failed", priority: "normal", videoId: "video2222222222", currentSegmentIndex: null, updatedAt: "2026-12-19T10:11:00Z" }
                ] })
            if (method === "GET" && path === "/api/admin/recommendations/freshness")
                return testCase.ok({ data: { avg_age_seconds: 3600, last_generated_at: null } })
            if (method === "GET" && path === "/api/admin/media/storage-stats")
                return testCase.ok({ data: { totalImages: 10, totalSize: 1048576, byType: [{ type: "poster", count: 10, size: 1048576 }] } })
            if (method === "GET" && path === "/api/debug/health")
                return testCase.ok({ status: "healthy", checks: [
                    { component: "postgresql", status: "healthy", responseTimeMs: 1, details: {} },
                    { component: "redis", status: "healthy", responseTimeMs: 1, details: {} }
                ] })
            if (method === "POST" && path === "/api/monitor/transport/failed/flush")
                return testCase.ok({ data: { flushed: 3 } })
            if (method === "POST" && path === "/api/admin/lyrics/bulk-fetch")
                return testCase.ok({ data: { jobsEnqueued: 2, skippedNoArtist: 1, skippedNoLength: 3 } })
            return testCase.ok({ data: null })
        }
    }

    function test_access_gate_and_super_admin_tabs() {
        const api = createApi()
        const plainAuth = createTemporaryObject(plainAuthComponent, testCase.Window.window.contentItem)
        const denied = createPage(api, plainAuth)
        wait(0)
        compare(denied.routeName, "admin.overview")
        verify(!denied.allowed)
        verify(findChild(denied, "accessDeniedState").visible)
        compare(api.requests.length, 0)
        denied.destroy()

        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const adminPage = createPage(api, adminAuth)
        wait(0)
        verify(adminPage.allowed)
        compare(adminPage.tabModel.length, 4)
        verify(adminPage.tabs.count === 4)
        adminPage.destroy()

        const superAuth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const superPage = createPage(api, superAuth)
        wait(0)
        compare(superPage.tabModel.length, 5)
        compare(superPage.tabModel[4].key, "diagnostics")
        superPage.destroy()
    }

    function test_dashboard_loads_stats_anomalies_and_quick_actions() {
        const api = createApi()
        api.responder = dashboardResponder()
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createPage(api, auth)
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDashboardTab" })
        const dashboard = page.tabLoader.item
        tryVerify(function() {
            return !dashboard.statsLoading && dashboard.stats !== null
                && !dashboard.statusLoading && dashboard.status !== null
                && !dashboard.transcodeLoading && dashboard.transcodeSessions.length === 2
                && !dashboard.freshnessLoading && dashboard.freshness !== null
                && !dashboard.storageLoading && dashboard.storageStats !== null
        })
        compare(api.calls("GET", "/api/debug/stats").length, 1)
        compare(api.calls("GET", "/api/monitor/status").length, 1)
        compare(api.calls("GET", "/api/transcode/sessions/").length, 1)
        compare(api.calls("GET", "/api/admin/recommendations/freshness").length, 1)
        compare(api.calls("GET", "/api/admin/media/storage-stats").length, 1)
        compare(dashboard.uptimeText, "1h 1m")
        compare(dashboard.memoryText, "64 MB")
        compare(dashboard.totalJobs, 8)
        compare(dashboard.failedTranscodes, 1)
        compare(dashboard.recsStale, false)
        verify(dashboard.redisConnected)

        findChild(dashboard, "quickHealthCheck").activate()
        tryVerify(function() { return !dashboard.healthLoading && dashboard.healthMessage.length > 0 })
        compare(dashboard.healthKind, "success")
        verify(dashboard.healthMessage.indexOf("2 checks healthy") >= 0)
        compare(api.calls("GET", "/api/debug/health").length, 1)

        findChild(dashboard, "quickBulkLyrics").activate()
        tryVerify(function() { return !dashboard.lyricsLoading && dashboard.actionMessage.indexOf("Enqueued 2 fetch jobs") >= 0 })
        compare(dashboard.actionKind, "success")
        compare(api.calls("POST", "/api/admin/lyrics/bulk-fetch").length, 1)

        findChild(dashboard, "quickFlushFailed").activate()
        const dialog = findChild(dashboard, "flushFailedDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return dashboard.actionMessage.indexOf("Flushed 3") >= 0 })
        const flushCalls = api.calls("POST", "/api/monitor/transport/failed/flush")
        compare(flushCalls.length, 1)
        compare(flushCalls[0].query.confirm, true)

        // A server refusal is shown inline.
        api.responder = function(method, path, body, query) {
            if (method === "POST" && path === "/api/admin/lyrics/bulk-fetch") return testCase.fail(403, "Forbidden")
            return dashboardResponder()(method, path, body, query)
        }
        findChild(dashboard, "quickBulkLyrics").activate()
        tryVerify(function() { return dashboard.actionKind === "error" && dashboard.actionMessage.indexOf("Forbidden") >= 0 })
        verify(findChild(dashboard, "actionNotice").messageText.text.indexOf("Forbidden") >= 0)
    }

    function jobsResponder() {
        const job = { jobId: "job-1", name: "Old Job", queue: "default", status: "failed", progress: null,
            attempt: 1, retried: false, startedAt: null, finishedAt: "2026-12-19T09:01:00Z",
            createdAt: "2026-12-19T09:00:00Z", updatedAt: "2026-12-19T09:01:00Z",
            duration: 60, cancellable: true, exceptionClass: "RuntimeException" }
        const failed = { id: "11", messageClass: "App\\Message", originalTransport: "async",
            errorClass: "RuntimeException", errorMessage: "boom", failedAt: "2026-12-19T09:05:00Z", retryCount: 1 }
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/monitor/status")
                return testCase.ok({ data: { counts: { queued: 0, running: 0, failed: 1 }, running: [] } })
            if (method === "GET" && path === "/api/monitor/jobs")
                return testCase.ok({ data: { items: [job], next_cursor: query.name ? null : "cursor-2", has_next_page: !query.name, per_page: 25 } })
            if (method === "GET" && path === "/api/monitor/jobs/job-1") return testCase.ok({ data: job })
            if (method === "POST" && path === "/api/monitor/jobs/job-1/retry") return testCase.ok({ data: { newJobId: "job-2" } })
            if (method === "POST" && path === "/api/monitor/jobs/job-1/cancel") return testCase.ok({ data: { cancelled: true } })
            if (method === "GET" && path === "/api/monitor/analytics/summary")
                return testCase.ok({ data: { statusCounts: { failed: 1, finished: 2 }, jobTypeBreakdown: [], successRate: 0.75, throughputPerHour: 4.5 } })
            if (method === "GET" && path === "/api/monitor/analytics/timing")
                return testCase.ok({ data: { executionTimes: [{ name: "lyrics", avg: 0.1, median: 0.09, p95: 0.15 }], queueLatency: [{ name: "lyrics", avg: 0.02 }] } })
            if (method === "GET" && path === "/api/monitor/analytics/failures")
                return testCase.ok({ data: { topFailingTypes: [], topExceptionClasses: [{ class: "RuntimeException", count: 1 }],
                    retryFrequency: { retried: 1, total: 2, rate: 0.5 },
                    recentFailures: [{ jobId: "job-1", name: "Old Job", exceptionClass: "RuntimeException", exceptionMessage: "boom", failedAt: "2026-12-19T09:01:00Z" }] } })
            if (method === "GET" && path === "/api/monitor/transport/status")
                return testCase.ok({ data: { asyncQueueDepth: 1, failedQueueDepth: 2, consumerName: "consumer-1", consumerRunning: true } })
            if (method === "GET" && path === "/api/monitor/transport/failed")
                return testCase.ok({ data: [failed], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } })
            if (method === "GET" && path === "/api/monitor/transport/failed/11") return testCase.ok({ data: failed })
            if (method === "POST" && path === "/api/monitor/transport/failed/11/retry") return testCase.ok({ data: { retried: "11" } })
            if (method === "DELETE" && path === "/api/monitor/transport/failed/11") return testCase.ok({ data: { removed: "11" } })
            if (method === "POST" && path === "/api/monitor/transport/failed/flush") return testCase.ok({ data: { flushed: 2 } })
            return testCase.ok({ data: null })
        }
    }

    function test_jobs_tab_detail_retry_cancel_and_failed_items() {
        const api = createApi()
        api.responder = jobsResponder()
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createPage(api, auth)
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDashboardTab" })
        tryVerify(function() {
            const dash = page.tabLoader.item
            return !dash.statsLoading && !dash.statusLoading && !dash.transcodeLoading
                && !dash.freshnessLoading && !dash.storageLoading
        })
        page.tabs.select("jobs")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminJobsTab" })
        const jobs = page.tabLoader.item
        tryVerify(function() {
            return !jobs.jobsLoading && jobs.jobs.length === 1
                && !jobs.overviewLoading && jobs.overview !== null
                && !jobs.transportLoading && jobs.transport !== null
                && !jobs.failedLoading && jobs.failedItems.length === 1
                && !jobs.summaryLoading && jobs.analyticsSummary !== null
                && !jobs.timingLoading && jobs.analyticsTiming !== null
                && !jobs.failuresLoading && jobs.analyticsFailures !== null
        })
        compare(api.calls("GET", "/api/monitor/jobs").length, 1)
        compare(api.calls("GET", "/api/monitor/transport/failed")[0].query.limit, 20)
        verify(api.calls("GET", "/api/monitor/analytics/summary")[0].query.from.length > 0)

        // Filter sends the name query.
        findChild(jobs, "jobsNameFilter").text = "Old"
        findChild(jobs, "jobsApplyFilters").activate()
        wait(0)
        tryVerify(function() { return api.calls("GET", "/api/monitor/jobs").length === 2 })
        const filtered = api.calls("GET", "/api/monitor/jobs")[1]
        compare(filtered.query.name, "Old")
        findChild(jobs, "jobsClearFilters").activate()
        wait(0)
        tryVerify(function() { return api.calls("GET", "/api/monitor/jobs").length === 3 })

        // Detail and retry.
        jobs.openJob("job-1")
        tryVerify(function() { return !jobs.jobDetailLoading && jobs.jobDetail !== null })
        compare(api.calls("GET", "/api/monitor/jobs/job-1").length, 1)
        findChild(jobs, "jobsRetryButton").activate()
        const dialog = findChild(jobs, "jobsConfirmDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return jobs.actionMessage.indexOf("New job ID: job-2") >= 0 })
        compare(api.calls("POST", "/api/monitor/jobs/job-1/retry").length, 1)
        tryVerify(function() { return !jobs.jobDetailLoading && jobs.jobDetail !== null })

        // Cancel requires confirmation too.
        findChild(jobs, "jobsCancelButton").activate()
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return jobs.actionMessage.indexOf("Job cancelled") >= 0 })
        compare(api.calls("POST", "/api/monitor/jobs/job-1/cancel").length, 1)

        // Failed transport item detail, retry and confirmed delete.
        jobs.openFailed("11")
        tryVerify(function() { return !jobs.failedDetailLoading && jobs.selectedFailed !== null })
        compare(api.calls("GET", "/api/monitor/transport/failed/11").length, 1)
        jobs.retryFailedItem("11")
        tryVerify(function() { return jobs.actionMessage.indexOf("retried") >= 0 })
        compare(api.calls("POST", "/api/monitor/transport/failed/11/retry").length, 1)
        findChild(jobs, "failedItemDelete-11").activate()
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return jobs.actionMessage.indexOf("deleted") >= 0 })
        compare(api.calls("DELETE", "/api/monitor/transport/failed/11").length, 1)
    }

    function schedulerResponder() {
        const job = { publicId: "sched-1", name: "Nightly lyrics", expression: "0 2 * * *", jobType: "messenger",
            command: "app:lyrics:fetch", status: "active", description: "Fetch lyrics", parameters: {},
            lastRunAt: null, nextRunAt: "2026-12-20T02:00:00Z", lastResult: null, runCount: 2,
            lastFailureAt: null, lastError: null, createdAt: "2026-12-19T00:00:00Z", updatedAt: "2026-12-19T00:00:00Z" }
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/scheduler/jobs") return testCase.ok({ data: [job] })
            if (method === "GET" && path === "/api/admin/scheduler/jobs/commands")
                return testCase.ok({ data: { messenger: { "app:lyrics:fetch": { description: "Fetch lyrics", parameters: {} } },
                    console: { "app:cache:clear": { description: "Clear cache", parameters: { limit: { type: "integer", required: false } } } } } })
            if (method === "GET" && path === "/api/admin/scheduler/jobs/sched-1") return testCase.ok({ data: job })
            if (method === "POST" && path === "/api/admin/scheduler/jobs/sched-1/trigger")
                return testCase.ok({ data: { occurrenceId: "occ-1", jobId: "sched-1" } })
            if (method === "POST" && path === "/api/admin/scheduler/jobs/sched-1/pause")
                return testCase.ok({ data: Object.assign({}, job, { status: "paused" }) })
            if (method === "PUT" && path === "/api/admin/scheduler/jobs/sched-1")
                return testCase.ok({ data: Object.assign({}, job, { name: body.name }) })
            if (method === "POST" && path === "/api/admin/scheduler/jobs")
                return testCase.ok({ data: Object.assign({}, job, { publicId: "sched-2", name: body.name, command: body.command }) })
            if (method === "POST" && path === "/api/admin/scheduler/jobs/sched-1/run")
                return testCase.ok({ data: job })
            if (method === "DELETE" && path === "/api/admin/scheduler/jobs/sched-1") return testCase.ok(null)
            return testCase.ok({ data: null })
        }
    }

    function test_scheduler_tab_crud_and_lifecycle_actions() {
        const api = createApi()
        api.responder = function(method, path, body, query) {
            if (path.indexOf("/api/monitor") === 0) return jobsResponder()(method, path, body, query)
            return schedulerResponder()(method, path, body, query)
        }
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createPage(api, auth)
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDashboardTab" })
        tryVerify(function() {
            const dash = page.tabLoader.item
            return !dash.statsLoading && !dash.statusLoading && !dash.transcodeLoading
                && !dash.freshnessLoading && !dash.storageLoading
        })
        page.tabs.select("scheduler")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminSchedulerTab" })
        const scheduler = page.tabLoader.item
        tryVerify(function() { return !scheduler.jobsLoading && scheduler.jobs.length === 1 && !scheduler.commandsLoading && scheduler.commandsData !== null })
        compare(api.calls("GET", "/api/admin/scheduler/jobs").length, 1)
        compare(api.calls("GET", "/api/admin/scheduler/jobs/commands").length, 1)

        scheduler.openJob("sched-1")
        tryVerify(function() { return !scheduler.detailLoading && scheduler.selectedJob !== null })
        findChild(scheduler, "schedulerTriggerButton").activate()
        tryVerify(function() { return scheduler.actionMessage.indexOf("Occurrence occ-1") >= 0 })
        compare(api.calls("POST", "/api/admin/scheduler/jobs/sched-1/trigger").length, 1)

        findChild(scheduler, "schedulerPauseButton").activate()
        tryVerify(function() { return scheduler.actionMessage.indexOf("paused") >= 0 })
        compare(api.calls("POST", "/api/admin/scheduler/jobs/sched-1/pause").length, 1)

        // Edit opens the form prefilled and saves with PUT.
        findChild(scheduler, "schedulerEditButton").activate()
        tryVerify(function() { return scheduler.formOpen && findChild(scheduler, "schedulerFormName").text === "Nightly lyrics" })
        findChild(scheduler, "schedulerFormName").text = "Nightly lyrics edited"
        findChild(scheduler, "schedulerFormSave").activate()
        tryVerify(function() { return api.calls("PUT", "/api/admin/scheduler/jobs/sched-1").length === 1 })
        const putCall = api.calls("PUT", "/api/admin/scheduler/jobs/sched-1")[0]
        compare(putCall.body.name, "Nightly lyrics edited")
        compare(putCall.body.expression, "0 2 * * *")
        compare(putCall.body.jobType, "messenger")
        compare(putCall.body.command, "app:lyrics:fetch")
        tryVerify(function() { return scheduler.actionMessage.indexOf("updated") >= 0 && !scheduler.formOpen })

        // Create requires fields and then posts the payload.
        findChild(scheduler, "schedulerCreateButton").activate()
        tryVerify(function() { return scheduler.formOpen })
        findChild(scheduler, "schedulerFormSave").activate()
        tryVerify(function() { return scheduler.formError.length > 0 })
        findChild(scheduler, "schedulerFormName").text = "Cache clear"
        findChild(scheduler, "schedulerFormExpression").text = "*/15 * * * *"
        const typeCombo = findChild(scheduler, "schedulerFormJobType")
        typeCombo.selectIndex(1)
        wait(0)
        const commandCombo = findChild(scheduler, "schedulerFormCommand")
        commandCombo.selectIndex(1)
        wait(0)
        findChild(scheduler, "schedulerFormSave").activate()
        tryVerify(function() { return api.calls("POST", "/api/admin/scheduler/jobs").length === 1 })
        const postCall = api.calls("POST", "/api/admin/scheduler/jobs")[0]
        compare(postCall.body.name, "Cache clear")
        compare(postCall.body.jobType, "console")
        compare(postCall.body.command, "app:cache:clear")
        tryVerify(function() { return scheduler.actionMessage.indexOf("created") >= 0 })

        // Delete is confirmed.
        scheduler.openJob("sched-1")
        tryVerify(function() { return scheduler.selectedJob !== null })
        findChild(scheduler, "schedulerDeleteButton").activate()
        const deleteDialog = findChild(scheduler, "schedulerDeleteDialog")
        tryVerify(function() { return deleteDialog.opened })
        deleteDialog.confirmButton.activate()
        tryVerify(function() { return scheduler.actionMessage.indexOf("deleted") >= 0 })
        compare(api.calls("DELETE", "/api/admin/scheduler/jobs/sched-1").length, 1)
    }

    function test_rate_limits_tab_and_super_only_clear() {
        const api = createApi()
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/monitor/rate-limiters")
                return testCase.ok({ data: { limiters: {
                    login: { policy: "sliding_window", limit: 5, interval: "60 seconds", description: "Login attempts", storageNamespace: "ns" },
                    api: { policy: "fixed_window", limit: 100, interval: "1 minute", description: "API calls", storageNamespace: "ns2" }
                }, count: 2 } })
            if (method === "DELETE" && path === "/api/monitor/rate-limiters/clear")
                return testCase.ok({ data: { cleared: true, limiters: ["login", "api"] } })
            if (path.indexOf("/api/monitor/") === 0) return jobsResponder()(method, path, body, query)
            return testCase.ok({ data: null })
        }
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createPage(api, auth)
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDashboardTab" })
        tryVerify(function() {
            const dash = page.tabLoader.item
            return !dash.statsLoading && !dash.statusLoading && !dash.transcodeLoading
                && !dash.freshnessLoading && !dash.storageLoading
        })
        page.tabs.select("rate-limits")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminRateLimitsTab" })
        const limits = page.tabLoader.item
        tryVerify(function() { return !limits.loading && limits.limiters.length === 2 })
        compare(limits.limiterRows.length, 2)
        const policies = limits.limiterRows.map(function(row) { return row[1] })
        verify(policies.indexOf("Sliding Window") >= 0)
        verify(policies.indexOf("Fixed Window") >= 0)
        verify(findChild(limits, "rateLimitsClearButton").visible)
        findChild(limits, "rateLimitsClearButton").activate()
        const dialog = findChild(limits, "rateLimitsClearDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return limits.actionKind === "success" && limits.actionMessage.indexOf("Cleared") >= 0 })
        const clearCall = api.calls("DELETE", "/api/monitor/rate-limiters/clear")
        compare(clearCall.length, 1)
        compare(clearCall[0].query.confirm, true)

        // An admin who is not a super admin sees the list but no clear action.
        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const adminPage = createPage(api, adminAuth)
        tryVerify(function() { return adminPage.tabLoader.item !== null && adminPage.tabLoader.item.objectName === "adminDashboardTab" })
        tryVerify(function() {
            const dash = adminPage.tabLoader.item
            return !dash.statsLoading && !dash.statusLoading && !dash.transcodeLoading
                && !dash.freshnessLoading && !dash.storageLoading
        })
        adminPage.tabs.select("rate-limits")
        tryVerify(function() { return adminPage.tabLoader.item !== null && adminPage.tabLoader.item.objectName === "adminRateLimitsTab" })
        const adminLimits = adminPage.tabLoader.item
        tryVerify(function() { return !adminLimits.loading })
        verify(!findChild(adminLimits, "rateLimitsClearButton").visible)
    }

    function test_diagnostics_tab_loads_and_deletes_spans() {
        const api = createApi()
        let spansCleared = false
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/debug/stats")
                return testCase.ok({ data: { workers: [{ worker_id: 1, pid: 123, process: { uptime: 60, pid: 123 },
                    memory: { usage: 10, peak: 20, real: 12, real_peak: 22 }, coroutines: { coroutine_num: 2, coroutine_peak_num: 3 } }],
                    missing_workers: [], worker_errors: [], redis: { connected: true, ping: true, db_size: 1 },
                    database: { connected: true, deadlocks: 3, transactions: 40, stats_reset: "2026-12-20T14:00:00Z" } } })
            if (method === "GET" && path === "/api/debug/coroutines")
                return testCase.ok({ workers: [{ worker_id: 1, coroutines: { coroutine_num: 2, coroutine_peak_num: 3 }, active_cids: [1, 2], channels: [] }],
                    missing_workers: [], worker_errors: [] })
            if (method === "GET" && path === "/api/debug/workers")
                return testCase.ok({ http_workers: { total: 4, active: 1, idle: 3 }, user_workers: { total: 1 } })
            if (method === "GET" && path === "/api/debug/spans")
                return testCase.ok(spansCleared ? [] : [{ trace_id: "t1", span_id: "s1", parent_span_id: null, operation_name: "GET /api/x",
                    service: "web", kind: "2", start_time_us: 1000000, duration_us: 2500,
                    attributes: {}, status_code: "ok", status_message: "", file_path: null, line_number: null }])
            if (method === "DELETE" && path === "/api/debug/spans") {
                spansCleared = true
                return testCase.ok({ status: "cleared" })
            }
            if (path.indexOf("/api/admin/media") === 0) return testCase.ok({ data: { totalImages: 0, totalSize: 0, byType: [] } })
            if (path.indexOf("/api/monitor") === 0) return testCase.ok({ data: { counts: {}, running: [] } })
            if (path.indexOf("/api/transcode") === 0) return testCase.ok({ data: [] })
            if (path === "/api/admin/recommendations/freshness") return testCase.ok({ data: { avg_age_seconds: 0 } })
            return testCase.ok({ data: null })
        }
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createPage(api, auth)
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDashboardTab" })
        tryVerify(function() {
            const dash = page.tabLoader.item
            return !dash.statsLoading && !dash.statusLoading && !dash.transcodeLoading
                && !dash.freshnessLoading && !dash.storageLoading
        })
        page.tabs.select("diagnostics")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminDiagnosticsTab" })
        const diag = page.tabLoader.item
        tryVerify(function() {
            return !diag.statsLoading && diag.stats !== null
                && !diag.coroutinesLoading && diag.coroutines !== null
                && !diag.workerStatsLoading && diag.workerStats !== null
                && !diag.spansLoading && diag.spans.length === 1
        })
        compare(api.calls("GET", "/api/debug/spans")[0].query.limit, 50)
        compare(diag.workerRows.length, 1)
        compare(diag.coroutineRows[0][3], "2")

        const databaseText = findChild(diag, "diagnosticsDatabaseText")
        verify(databaseText.visible)
        verify(databaseText.text.indexOf("Connected · deadlocks 3 · transactions 40 · counted since ") === 0, databaseText.text)

        findChild(diag, "diagnosticsDeleteSpans").activate()
        const dialog = findChild(diag, "diagnosticsDeleteSpansDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return diag.actionKind === "success" && diag.actionMessage.indexOf("deleted") >= 0 })
        compare(api.calls("DELETE", "/api/debug/spans").length, 1)
        tryVerify(function() { return diag.spans.length === 0 })
    }
}
