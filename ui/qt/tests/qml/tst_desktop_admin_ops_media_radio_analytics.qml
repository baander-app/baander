import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminOpsMediaRadioAnalytics"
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
        id: routerComponent
        QtObject {
            property var query: ({})
            signal routeChanged()
            function replace(path) {}
        }
    }

    Component { id: mediaComponent; AdminMediaPage {} }
    Component { id: radioComponent; AdminRadioPage {} }
    Component { id: analyticsComponent; AdminAnalyticsPage {} }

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

    function test_media_tabs_transcode_storage_missing_check_and_prune() {
        const api = createApi()
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/transcode/sessions/")
                return testCase.ok({ data: [
                    { publicId: "sess-1", state: "active", priority: "high", videoId: "video1234567890", currentSegmentIndex: 2, createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:01:00Z" },
                    { publicId: "sess-2", state: "completed", priority: "normal", videoId: "video2222222222", currentSegmentIndex: 4, createdAt: "2026-12-19T09:00:00Z", updatedAt: "2026-12-19T09:10:00Z" },
                    { publicId: "sess-3", state: "failed", priority: "normal", videoId: "video3333333333", currentSegmentIndex: null, createdAt: "2026-12-19T08:00:00Z", updatedAt: "2026-12-19T08:10:00Z" }
                ] })
            if (method === "GET" && path === "/api/admin/media/storage-stats")
                return testCase.ok({ data: { totalImages: 12, totalSize: 2097152, byType: [{ type: "poster", count: 10, size: 1572864 }, { type: "backdrop", count: 2, size: 524288 }] } })
            if (method === "GET" && path === "/api/admin/media/missing-check")
                return testCase.ok({ data: { totalImages: 12, missingCount: 1, missingImages: [{ publicId: "img-1", path: "/media/a.jpg", type: "poster" }] } })
            if (method === "POST" && path === "/api/admin/media/prune-missing")
                return testCase.ok({ data: { dispatched: true } })
            return testCase.ok({ data: null })
        }
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(mediaComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        compare(page.routeName, "admin.media")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminMediaTranscodeTab" })
        const transcode = page.tabLoader.item
        tryVerify(function() { return !transcode.loading && transcode.sessions.length === 3 })
        compare(transcode.activeCount, 1)
        compare(transcode.completedCount, 1)
        compare(transcode.failedCount, 1)
        compare(api.calls("GET", "/api/transcode/sessions/").length, 1)

        page.tabs.select("storage")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminMediaStorageTab" })
        const storage = page.tabLoader.item
        tryVerify(function() { return !storage.statsLoading && storage.stats !== null })
        compare(storage.stats.totalImages, 12)
        compare(findChild(storage, "mediaTotalSizeCard").valueText.text, "2.0 MB")

        findChild(storage, "mediaCheckMissing").activate()
        tryVerify(function() { return !storage.missingLoading && storage.missingResult !== null })
        compare(storage.missingResult.missingCount, 1)
        compare(api.calls("GET", "/api/admin/media/missing-check").length, 1)

        findChild(storage, "mediaPruneMissing").activate()
        const dialog = findChild(storage, "mediaPruneDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return storage.pruneKind === "success" && storage.pruneMessage.indexOf("Prune job dispatched") >= 0 })
        compare(api.calls("POST", "/api/admin/media/prune-missing").length, 1)

        // Regular admins cannot see the missing/prune actions.
        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const adminPage = createTemporaryObject(mediaComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: adminAuth })
        tryVerify(function() { return adminPage.tabLoader.item !== null && adminPage.tabLoader.item.objectName === "adminMediaTranscodeTab" })
        tryVerify(function() { return !adminPage.tabLoader.item.loading && adminPage.tabLoader.item.sessions.length === 3 })
        adminPage.tabs.select("storage")
        tryVerify(function() { return adminPage.tabLoader.item !== null && adminPage.tabLoader.item.objectName === "adminMediaStorageTab" })
        const adminStorage = adminPage.tabLoader.item
        verify(!findChild(adminStorage, "mediaCheckMissing").visible)
        verify(!findChild(adminStorage, "mediaPruneMissing").visible)
    }

    function downloadRow(id, fields) {
        return Object.assign({
            id: id, userId: "user00000000000000001", userName: "Astrid", video: "video0000000000000001",
            title: "Stalker", device: "device000000000000001", state: "ready", reason: null,
            sizeBytes: 1572864, ageSeconds: 3900, createdAt: "2026-12-19T10:00:00Z"
        }, fields || ({}))
    }

    function downloadList(rows) {
        return testCase.ok({ data: rows, meta: { storageInUseBytes: 3145728, storageLimitBytes: 10737418240 } })
    }

    function openDownloadsTab(api) {
        const auth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const router = createTemporaryObject(routerComponent, testCase.Window.window.contentItem, { query: { tab: "downloads" } })
        const page = createTemporaryObject(mediaComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth, router: router })
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminMediaDownloadsTab" })
        return page.tabLoader.item
    }

    function test_media_downloads_tab_lists_holders_states_and_storage() {
        const api = createApi()
        const rows = [
            downloadRow("download0000000000001"),
            downloadRow("download0000000000002", { userId: null, userName: null, title: null, state: "failed", reason: "server_storage_full" })
        ]
        api.responder = function(method, path) {
            if (method === "GET" && path === "/api/admin/downloads") return testCase.downloadList(rows)
            return null
        }
        const tab = openDownloadsTab(api)
        tryVerify(function() { return findChild(tab, "downloadRow-download0000000000002") !== null })
        compare(findChild(tab, "downloadsStorage").value, "3.0 MB")
        compare(findChild(tab, "downloadsStorage").sub, "of 10.0 GB limit")

        const first = findChild(tab, "downloadRow-download0000000000001")
        compare(findChild(first, "downloadTitle").text, "Stalker")
        compare(findChild(first, "downloadOwner").text, "Astrid · user00000000000000001 · device device000000000000001")
        compare(findChild(first, "downloadState").text, "Ready · 1.5 MB · 1h 5m old")
        verify(findChild(first, "downloadDiscard-download0000000000001").visible)

        const second = findChild(tab, "downloadRow-download0000000000002")
        compare(findChild(second, "downloadTitle").text, "—")
        compare(findChild(second, "downloadOwner").text, "— · device device000000000000001")
        compare(findChild(second, "downloadState").text, "Failed · Download storage full · 1.5 MB · 1h 5m old")
        verify(!findChild(second, "downloadDiscard-download0000000000002").visible)

    }

    function test_media_downloads_tab_loads_the_next_page_on_request() {
        const api = createApi()
        const rows = Array.from({ length: 60 }, (_, index) => downloadRow("download" + String(index + 1).padStart(13, "0")))
        api.responder = function(method, path, body, query) {
            if (method !== "GET" || path !== "/api/admin/downloads") return null
            const from = query.cursor ? rows.findIndex(row => row.id === query.cursor) + 1 : 0
            const page = rows.slice(from, from + Number(query.limit))
            const nextCursor = from + page.length < rows.length ? page[page.length - 1].id : null
            return testCase.ok({ data: page, meta: { nextCursor: nextCursor, storageInUseBytes: 3145728, storageLimitBytes: 10737418240 } })
        }
        const tab = openDownloadsTab(api)
        tryVerify(function() { return tab.downloads.length === 50 })
        verify(findChild(tab, "downloadsLoadMore").visible)
        findChild(tab, "downloadsLoadMore").activate()
        tryVerify(function() { return tab.downloads.length === 60 })
        verify(!findChild(tab, "downloadsLoadMore").visible)
        compare(findChild(tab, "downloadsStorage").value, "3.0 MB")
    }

    function test_media_downloads_discard_confirms_and_shows_a_refusal() {
        const api = createApi()
        const id = "download0000000000001"
        const path = "/api/admin/downloads/" + id
        let refuse = true
        let rows = [downloadRow(id)]
        api.responder = function(method, requested) {
            if (method === "GET" && requested === "/api/admin/downloads") return testCase.downloadList(rows)
            if (method === "DELETE" && requested === path) {
                if (refuse) return testCase.fail(404, "Download not found.")
                rows = []
                return testCase.ok({ data: testCase.downloadRow(id, { state: "released" }) })
            }
            return null
        }
        const tab = openDownloadsTab(api)
        const button = function() { return findChild(tab, "downloadDiscard-" + id) }
        tryVerify(function() { return button() !== null })
        const dialog = findChild(tab, "downloadsDiscardDialog")

        button().activate()
        tryVerify(function() { return dialog.opened })
        verify(dialog.message.indexOf("Stalker is cancelled") === 0)
        verify(dialog.message.indexOf("Files already on devices stay there.") > 0)
        compare(api.calls("DELETE", path).length, 0)
        dialog.cancelButton.activate()
        tryVerify(function() { return !dialog.visible })
        compare(api.calls("DELETE", path).length, 0)

        button().activate()
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return tab.discardError.length > 0 && dialog.opened })
        const notice = findChild(dialog.contentItem, "downloadsDiscardError")
        compare(notice.text, "The download was not discarded: Download not found.")
        compare(api.calls("DELETE", path).length, 1)

        refuse = false
        const listed = api.calls("GET", "/api/admin/downloads").length
        dialog.confirmButton.activate()
        tryVerify(function() { return findChild(tab, "downloadsEmpty").visible })
        compare(api.calls("DELETE", path).length, 2)
        compare(api.calls("GET", "/api/admin/downloads").length, listed + 1)
        verify(!dialog.opened)
    }

    function test_radio_stats_search_country_filter_and_partial_note() {
        const api = createApi()
        let total = 3
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/radio/countries")
                return testCase.ok({ data: [{ code: "SE", name: "Sweden" }, { code: "US", name: "United States" }] })
            if (method === "GET" && path === "/api/radio/stations")
                return testCase.ok({ data: [
                    { publicId: "station-1", name: "Radio Jazz", country: "SE", genres: ["jazz", "smooth"], streams: [{ bitrate: 128 }], logo: "logo.png", lastCheckedAt: "2026-12-19T10:00:00Z" },
                    { publicId: "station-2", name: "Rock FM", country: "US", genres: [], streams: [], logo: null, lastCheckedAt: null }
                ], meta: { total: total, limit: 500, offset: 0 } })
            return testCase.ok({ data: null })
        }
        const auth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(radioComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        compare(page.routeName, "admin.radio")
        tryVerify(function() { return !page.loading && page.stations.length === 2 && !page.countriesLoading && page.countries.length === 2 })
        compare(page.total, 3)
        compare(page.stationRows.length, 2)
        compare(page.stationRows[0][2], "jazz, smooth")
        compare(page.stationRows[0][3], "128k")
        compare(page.stationRows[1][4], "0")
        verify(!page.complete)
        verify(findChild(page, "radioPartialNote").visible)
        verify(findChild(page, "radioCountriesStat").visible === false)
        verify(findChild(page, "radioStationsStat").visible)

        findChild(page, "radioSearchField").text = "jazz"
        findChild(page, "radioApplyFilters").activate()
        tryVerify(function() { return api.calls("GET", "/api/radio/stations").length === 2 })
        let call = api.calls("GET", "/api/radio/stations")[1]
        compare(call.query.q, "jazz")
        compare(call.query.limit, 500)

        const countryCombo = findChild(page, "radioCountryFilter")
        countryCombo.selectIndex(1)
        tryVerify(function() { return api.calls("GET", "/api/radio/stations").length === 3 })
        call = api.calls("GET", "/api/radio/stations")[2]
        compare(call.query.country, "SE")
        compare(call.query.q, "jazz")

        // A refusal is visible and retryable.
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/radio/stations") return testCase.fail(500, "Radio service unavailable")
            return testCase.ok({ data: null })
        }
        findChild(page, "radioApplyFilters").activate()
        tryVerify(function() { return page.loadError.indexOf("Radio service unavailable") >= 0 })
        verify(findChild(page, "radioLoadError").visible)
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/radio/stations") return testCase.ok({ data: [], meta: { total: 0, limit: 500, offset: 0 } })
            return testCase.ok({ data: null })
        }
        findChild(page, "radioApplyFilters").activate()
        tryVerify(function() { return !page.loading && page.loadError.length === 0 && page.stations.length === 0 })
        verify(findChild(page, "radioStationsTable").visible)
    }

    function test_analytics_activity_and_recommendations_actions() {
        const api = createApi()
        let jobState = "pending"
        let failGenerate = false
        const job = {
            public_id: "rec-1", status: "pending", is_full: true, total_songs: 10, completed_songs: 2,
            current_strategy: "content", strategy_counts: { content: 1 }, progress_percentage: 20,
            created_at: "2026-12-19T10:00:00Z", started_at: "2026-12-19T10:00:05Z", completed_at: null,
            fail_reason: null, metadata: { trigger: "admin" }, original_job_id: null
        }
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/activity/summary")
                return testCase.ok({ data: { total_plays: 42, unique_tracks: 20, unique_artists: 8, total_listening_time: 7200 } })
            if (method === "GET" && path === "/api/admin/activity/engagement")
                return testCase.ok({ data: { active_users: 5, avg_plays_per_user: 8.4, avg_session_length: 360.4 } })
            if (method === "GET" && path === "/api/admin/activity/top-tracks")
                return testCase.ok({ data: [{ track_name: "Song A", artist_name: "Artist A", album_name: "Album A", play_count: 12 }] })
            if (method === "GET" && path === "/api/admin/activity/top-artists")
                return testCase.ok({ data: [{ artist_name: "Artist A", play_count: 12 }] })
            if (method === "GET" && path === "/api/admin/recommendations/coverage")
                return testCase.ok({ data: { total_tracks: 100, tracks_with_recommendations: 60, tracks_without_recommendations: 40, coverage_percentage: 60, tracks_with_measured_sound: 45 } })
            if (method === "GET" && path === "/api/admin/recommendations/source-quality")
                return testCase.ok({ data: { by_source_type: { collaborative: 30, content: 20 }, avg_confidence_score: 0.875 } })
            if (method === "GET" && path === "/api/admin/recommendations/freshness")
                return testCase.ok({ data: { avg_age_seconds: 7200, last_generated_at: "2026-12-19T08:00:00Z" } })
            if (method === "GET" && path === "/api/admin/recommendations/jobs")
                return testCase.ok({ data: [Object.assign({}, job, { status: jobState })] })
            if (method === "GET" && path === "/api/admin/recommendations/jobs/rec-1")
                return testCase.ok({ data: Object.assign({}, job, { status: jobState }) })
            if (method === "DELETE" && path === "/api/admin/recommendations/jobs/rec-1") {
                jobState = "cancelled"
                return { ok: true, status: 204, data: null, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false }
            }
            if (method === "POST" && path === "/api/admin/recommendations/jobs/rec-1/requeue")
                return testCase.ok({ data: { public_id: "rec-2", mode: "full", status: "pending" } })
            if (method === "POST" && path === "/api/admin/recommendations/generate") {
                if (failGenerate) return testCase.fail(422, "No songs to process")
                return testCase.ok({ data: { public_id: "rec-3", mode: body.mode, status: "pending", execution: "async" } })
            }
            return testCase.ok({ data: null })
        }
        const auth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(analyticsComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        compare(page.routeName, "admin.analytics")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminAnalyticsActivityTab" })
        const activity = page.tabLoader.item
        tryVerify(function() {
            return !activity.summaryLoading && activity.summary !== null
                && !activity.engagementLoading && activity.engagement !== null
                && !activity.tracksLoading && activity.topTracks.length === 1
                && !activity.artistsLoading && activity.topArtists.length === 1
        })
        compare(activity.summary.total_plays, 42)
        compare(activity.topTrackRows[0][1], "Song A")
        const summaryCall = api.calls("GET", "/api/admin/activity/summary")[0]
        verify(summaryCall.query.from.length === 10)
        verify(summaryCall.query.to.length === 10)

        // Empty range is rejected client-side and visibly.
        findChild(activity, "activityFrom").text = ""
        findChild(activity, "activityApply").activate()
        wait(0)
        compare(activity.validationError.length > 0, true)
        verify(findChild(activity, "activityValidationError").visible)
        compare(api.calls("GET", "/api/admin/activity/summary").length, 1)

        findChild(activity, "activityFrom").text = "2026-11-19"
        findChild(activity, "activityApply").activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/activity/summary").length === 2 })
        compare(api.calls("GET", "/api/admin/activity/summary")[1].query.from, "2026-11-19")
        tryVerify(function() {
            return !activity.summaryLoading && !activity.engagementLoading
                && !activity.tracksLoading && !activity.artistsLoading
        })

        page.tabs.select("recommendations")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminAnalyticsRecommendationsTab" })
        const rec = page.tabLoader.item
        tryVerify(function() {
            return !rec.coverageLoading && rec.coverage !== null
                && !rec.qualityLoading && rec.quality !== null
                && !rec.freshnessLoading && rec.freshness !== null
                && !rec.jobsLoading && rec.jobs.length === 1
                && rec.activeJob !== null
        })
        compare(rec.sourceQualityRows.length, 2)
        compare(findChild(rec, "recommendationsMeasuredSound").text, "45 of 100 songs measured for similar sound")
        compare(findChild(rec, "recommendationsGenerate").enabled, false)

        // Cancel active job after confirm.
        findChild(rec, "recommendationsCancelActive").activate()
        const dialog = findChild(rec, "recommendationsConfirmDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return rec.actionKind === "success" && rec.actionMessage.indexOf("cancelled") >= 0 })
        compare(api.calls("DELETE", "/api/admin/recommendations/jobs/rec-1").length, 1)
        tryVerify(function() { return rec.activeJob === null && rec.jobs.length === 1 && rec.jobs[0].status === "cancelled" })

        // Requeue the cancelled job.
        tryVerify(function() { return findChild(rec, "recommendationJobRequeue-rec-1") !== null })
        findChild(rec, "recommendationJobRequeue-rec-1").activate()
        tryVerify(function() { return rec.actionMessage.indexOf("requeued as rec-2") >= 0 })
        compare(api.calls("POST", "/api/admin/recommendations/jobs/rec-1/requeue").length, 1)

        // Job detail endpoint.
        rec.openJob("rec-1")
        tryVerify(function() { return !rec.jobDetailLoading && rec.selectedJob !== null })
        compare(api.calls("GET", "/api/admin/recommendations/jobs/rec-1").length, 1)
        compare(rec.selectedJob.public_id, "rec-1")

        // Generate in full mode.
        const mode = findChild(rec, "recommendationsMode")
        mode.selectIndex(1)
        wait(0)
        findChild(rec, "recommendationsGenerate").activate()
        tryVerify(function() { return api.calls("POST", "/api/admin/recommendations/generate").length === 1 })
        compare(api.calls("POST", "/api/admin/recommendations/generate")[0].body.mode, "full")
        tryVerify(function() { return rec.actionMessage.indexOf("started (job rec-3)") >= 0 })

        // Server refusal is visible.
        failGenerate = true
        findChild(rec, "recommendationsGenerate").activate()
        tryVerify(function() { return rec.actionKind === "error" && rec.actionMessage.indexOf("No songs to process") >= 0 })
        verify(findChild(rec, "recommendationsNotice").messageText.text.indexOf("No songs to process") >= 0)
    }
}
