import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The lists of the administration with many rows: one Tab stop each, the arrow keys inside, and the focus always in sight. */
TestCase {
    id: testCase
    name: "DesktopAdminKeyboard"
    when: windowShown
    width: 1200
    height: 700

    readonly property string day: "2026-12-22T10:00:00Z"

    ScreenReader { id: reader }
    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: security; AdminSecurityPage {} }
    Component { id: library; AdminLibraryPage {} }
    Component { id: libraryDetail; AdminLibraryDetailPage { params: ({ id: "lib0" }) } }
    Component { id: overview; AdminOverviewPage {} }
    Component { id: media; AdminMediaPage {} }
    Component { id: parties; AdminPartiesPage {} }
    Component { id: radio; AdminRadioPage {} }
    Component { id: analytics; AdminAnalyticsPage {} }
    Component { id: logs; AdminLogsPage {} }

    function many(count, make) { return Array.from({ length: count }, (_, index) => make(index)) }
    function page(rows) { return { ok: true, status: 200, data: { data: rows, meta: { total: rows.length, limit: 50, offset: 0 } }, error: "" } }

    /** Around a page or a layer the shell scrolls by key. */
    Component {
        id: shellKeys
        FocusScope {
            id: keys
            anchors.fill: parent
            Keys.onPressed: event => event.accepted = DesktopKeys.scrolls(event, keys)
        }
    }

    function open(component, route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = routes
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const item = createTemporaryObject(component, createTemporaryObject(shellKeys, testCase.Window.window.contentItem),
                                           { client: client, auth: server.superAdmin, router: router, width: testCase.width, height: testCase.height })
        return { server: server, client: client, page: item }
    }

    function user(index, values) {
        return Object.assign({ publicId: "u" + index, email: "u" + index + "@baander.app", name: "Member " + index, roles: ["ROLE_USER"],
            disabled: false, guest: false, guestExpiresAt: null, createdAt: testCase.day }, values)
    }
    function block(index) {
        return { publicId: "b" + index, ipAddress: "192.0.2." + index, email: "bot@baander.app", fieldValue: "x", userAgent: "curl", createdAt: testCase.day }
    }
    function oauthClient(index, values) {
        return Object.assign({ clientId: "c" + index, name: "App " + index, type: "confidential", authMethod: "client_secret_post", jwksUri: null,
            redirectUris: [], revoked: false, createdAt: testCase.day }, values)
    }
    function mediaLibrary(index) {
        return { publicId: "lib" + index, name: "Library " + index, slug: "l" + index, path: "/media/" + index, type: "tv_show", sortOrder: index }
    }
    function genre(index) { return { publicId: "g" + index, name: "Genre " + String(index).padStart(2, "0"), slug: "genre-" + index, parentId: null, mbid: null } }
    function duplicates(index) {
        const album = title => ({ publicId: title, title: title, year: 1992, artists: [{ name: "ABBA" }], coverImage: null })
        return { albumIds: ["a" + index, "b" + index], confidence: 0.96, albumCount: 2, albums: [album("Gold " + index), album("Gold again " + index)] }
    }
    function job(index) {
        return { jobId: "j" + index, name: "Scan " + index, status: "finished", queue: "default", attempt: 1, createdAt: testCase.day }
    }
    function failure(index) {
        return { id: String(index), messageClass: "App\\Message" + index, originalTransport: "async", errorClass: "Error", errorMessage: "boom",
            failedAt: testCase.day, retryCount: 1 }
    }
    function scheduled(index) {
        return { publicId: "s" + index, name: "Job " + index, expression: "0 2 * * *", jobType: "messenger", command: "app:run", status: "active",
            parameters: {}, runCount: 1 }
    }
    function download(index, values) {
        return Object.assign({ id: "d" + index, userName: "Astrid", title: "Film " + index, device: "tv", state: "ready", sizeBytes: 100, ageSeconds: 60,
            createdAt: testCase.day }, values)
    }
    function party(index) {
        return { publicId: "p" + index, kind: "watch_party", hostName: "Ada", currentItem: { title: "Film " + index }, playbackState: "playing",
            members: many(4, member => ({ userId: "m" + index + member, name: "Guest " + index + member, role: "member", state: "following" })),
            maxMembers: 8, runningSeconds: 60, transcodeSlotsInUse: 0 }
    }
    function room(index) { return { publicId: "r" + index, name: "Room " + index, ownerName: "Ada", runningPartyId: null } }
    function recommendation(index) {
        return { public_id: "rec" + index, status: "failed", is_full: true, total_songs: 10, completed_songs: 2, created_at: testCase.day }
    }
    function logSource(index) {
        return { id: "src" + index, node: "node1", name: "/var/log/" + index + ".log", service: null, kind: "file", format: "text", size: 1,
            status: "following", available: true, issues: [] }
    }

    readonly property var metadataRoutes: ({
        "/api/admin/metadata/providers": many(8, index => ({ id: "provider" + index, name: "Provider " + index, enabled: true, configured: true })),
        "/api/admin/metadata/match/reviews": { items: many(30, index => ({ albumPublicId: "a" + index, title: "Album " + index, artist: "ABBA",
            reason: "low_score", bestScore: 70, checkedAt: day })), next_cursor: null, has_next_page: false },
        "/api/admin/video-matches/reviews": { items: many(30, index => ({ kind: "movie", publicId: "v" + index, ownerKind: "movie", ownerPublicId: "v" + index,
            title: "Film " + index, path: null, libraryName: "Films", reason: "no_candidates", checkedAt: day })), nextCursor: null, hasNextPage: false,
            pausedProviders: [] }
    })
    readonly property var jobRoutes: ({
        "/api/monitor/jobs": { items: many(25, job), next_cursor: null, has_next_page: false },
        "/api/monitor/transport/failed": page(many(12, failure)),
        "/api/monitor/status": { counts: {}, running: [] }
    })
    readonly property var detailRoutes: ({
        "/api/libraries/lib0": mediaLibrary(0),
        "/api/admin/metadata/providers": many(6, index => ({ id: "provider" + index, name: "Provider " + index, enabled: true, configured: true })),
        "/api/admin/video-matches/libraries/lib0/provider-order": { providers: many(6, index => "provider" + index) },
        "/api/admin/library/lib0/intro-analysis": { enabled: true, seasons: [{ seasonId: "s1", seriesTitle: "Show", seasonNumber: 1 }] },
        "/api/admin/library/lib0/season/s1/intro": { episodes: many(20, index => ({ episodeId: "e" + index, placementId: "p" + index, episodeNumber: index,
            episodeTitle: "Part " + index, filePath: "/tv/" + index, noIntro: false, startSeconds: 1, endSeconds: 2, source: "chapter" })) }
    })
    readonly property var partyRoutes: ({ "/api/admin/parties": many(6, party), "/api/admin/party-rooms": many(20, room) })

    /** `first` and `last` name the ends of a list, `row` the actions of its first row, and `stops` is what Tab passes on the page at most. */
    function test_a_list_is_one_tab_stop_data() {
        return [
            { tag: "users", component: security, route: "/admin/security", routes: { "/api/admin/users": page(many(50, user)) }, stops: 7,
              first: "Edit: u0@baander.app", last: "Delete: u49@baander.app",
              row: ["Edit", "Roles", "Library access", "Reset password", "Reset TOTP", "Verify email", "Settings", "Toggle party hosting", "Disable", "Delete"]
                .map(name => name + ": u0@baander.app") },
            { tag: "login blocks", component: security, route: "/admin/security?tab=login-blocks", stops: 5,
              routes: { "/api/admin/login-blocks": page(many(25, block)) }, first: "Delete: 192.0.2.0", last: "Delete: 192.0.2.24" },
            { tag: "OAuth clients", component: security, route: "/admin/security?tab=oauth-clients", stops: 5,
              routes: { "/api/admin/oauth/clients": page(many(20, oauthClient)) }, first: "Rotate secret: App 0", last: "Revoke: App 19",
              row: ["Rotate secret: App 0", "Revoke: App 0"] },
            { tag: "libraries", component: library, route: "/admin/library", stops: 5, routes: { "/api/libraries": many(15, mediaLibrary) },
              first: "Scan: Library 0", last: "Delete: Library 14", row: ["Scan", "Detail", "Edit", "Delete"].map(name => name + ": Library 0") },
            { tag: "genres", component: library, route: "/admin/library?tab=genres", stops: 6, routes: { "/api/genres/": many(60, genre) },
              first: "Members: Genre 00", last: "Delete: Genre 59", row: ["Members", "Edit", "Delete"].map(name => name + ": Genre 00") },
            { tag: "duplicates", component: library, route: "/admin/library?tab=duplicates", stops: 5,
              routes: { "/api/libraries": [mediaLibrary(0)], "/api/admin/albums/duplicates": many(12, duplicates) },
              first: "Merge: Gold 0, Gold again 0", last: "Merge: Gold 11, Gold again 11" },
            { tag: "providers", component: library, route: "/admin/library?tab=metadata", stops: 12, routes: metadataRoutes,
              first: "Provider 0", last: "Provider 7" },
            { tag: "album reviews", component: library, route: "/admin/library?tab=metadata", stops: 12, routes: metadataRoutes,
              first: "Match: Album 0", last: "Match: Album 29" },
            { tag: "video reviews", component: library, route: "/admin/library?tab=metadata", stops: 12, routes: metadataRoutes,
              first: "Review: Film 0", last: "Review: Film 29" },
            { tag: "provider order", component: libraryDetail, route: "/admin/library/lib0", stops: 12, routes: detailRoutes,
              first: "Down: provider0", last: "Up: provider5" },
            { tag: "intros", component: libraryDetail, route: "/admin/library/lib0", stops: 12, routes: detailRoutes,
              first: "Edit intro: Episode 0: Part 0", last: "Edit intro: Episode 19: Part 19" },
            { tag: "jobs", component: overview, route: "/admin?tab=jobs", stops: 16, routes: jobRoutes,
              first: "Scan 0", last: "Scan 24" },
            { tag: "ranges", component: overview, route: "/admin?tab=jobs", stops: 16, routes: jobRoutes, first: "1h", last: "30d",
              row: ["1h", "6h", "24h", "7d", "30d"] },
            { tag: "failed messages", component: overview, route: "/admin?tab=jobs", stops: 16, routes: jobRoutes,
              first: "View: App\\Message0", last: "Delete: App\\Message11", row: ["View", "Retry", "Delete"].map(name => name + ": App\\Message0") },
            { tag: "scheduled jobs", component: overview, route: "/admin?tab=scheduler", stops: 6,
              routes: { "/api/admin/scheduler/jobs": many(30, scheduled) }, first: "Job 0", last: "Job 29" },
            { tag: "dashboard cards", component: overview, route: "/admin", stops: 8, routes: {}, first: "Uptime", last: "Jobs",
              row: ["Uptime", "Memory", "Redis", "Jobs"] },
            { tag: "rate limits", component: overview, route: "/admin?tab=rate-limits", stops: 5,
              routes: { "/api/monitor/rate-limiters": { limiters: many(30, index => "limit" + String(index).padStart(2, "0"))
                .reduce((all, name) => Object.assign(all, { [name]: { policy: "fixed_window", limit: 5, interval: "1 minute", description: "Calls" } }), {}) } },
              first: "Name: limit00", last: "Name: limit29" },
            { tag: "downloads", component: media, route: "/admin/media?tab=downloads", stops: 5,
              routes: { "/api/admin/downloads": { ok: true, status: 200, data: { data: many(40, download), meta: { nextCursor: null } }, error: "" } },
              first: "Discard the download of Film 0", last: "Discard the download of Film 39" },
            { tag: "parties", component: parties, route: "/admin/parties", stops: 4, routes: partyRoutes,
              first: "End Party: Film 0", last: "Remove: Guest 53" },
            { tag: "party rooms", component: parties, route: "/admin/parties", stops: 4, routes: partyRoutes,
              first: "Delete Room: Room 0", last: "Delete Room: Room 19" },
            { tag: "radio stations", component: radio, route: "/admin/radio", stops: 6,
              routes: { "/api/radio/stations": page(many(80, index => ({ publicId: "s" + index, name: "Station " + index, country: "SE", genres: [], streams: [] }))) },
              first: "Name: Station 0", last: "Name: Station 79" },
            { tag: "recommendation jobs", component: analytics, route: "/admin/analytics?tab=recommendations", stops: 6,
              routes: { "/api/admin/recommendations/jobs": many(20, recommendation) }, first: "View: ", last: "Retry: ", row: ["View: ", "Retry: "] },
            { tag: "log sources", component: logs, route: "/admin/logs", stops: 16,
              routes: { "/api/admin/logs/sources": { items: many(40, logSource), nodes: [], channels: [], coverage: { complete: true, reasons: [] } },
                "/api/admin/logs/entries": { items: [], nextCursor: null, coverage: { complete: true, reasons: [] } } },
              first: "0.log", last: "39.log" }
        ]
    }

    function test_a_list_is_one_tab_stop(row) {
        const { page } = open(row.component, row.route, row.routes)
        soon(() => controls(page).some(item => nameOf(item).startsWith(row.first)),
             () => "no " + row.first + " among " + controls(page).map(nameOf).slice(-20).join(" | "))
        waitForRendering(page)

        page.forceActiveFocus()
        const stops = []
        for (let presses = 0; presses < 60; ++presses) {
            keyClick(Qt.Key_Tab)
            if (stops.indexOf(focused()) >= 0) break
            stops.push(focused())
            verify(inSight(page), nameOf(focused()) + " is out of sight")
        }
        verify(stops.length <= row.stops, stops.length + " stops: " + stops.map(nameOf).slice(0, 20).join(" | "))

        // The arrow keys start from where Tab goes to.
        const first = stops.find(item => nameOf(item).startsWith(row.first))
        verify(first, "Tab does not reach " + row.first + " but " + stops.map(nameOf).join(" | "))
        first.forceActiveFocus()
        for (let presses = 0; presses < 12 && !nameOf(focused()).startsWith(row.last); ++presses) {
            const from = focused()
            keyClick(Qt.Key_Down)
            // At the end of the list the key scrolls the page.
            if (focused() === from) break
            verify(inSight(page), nameOf(focused()) + " is out of sight")
        }
        keyClick(Qt.Key_End)
        verify(nameOf(focused()).startsWith(row.last), "End goes to " + nameOf(focused()))
        verify(inSight(page), nameOf(focused()) + " is out of sight")
        keyClick(Qt.Key_Home)
        verify(nameOf(focused()).startsWith(row.first), "Home goes to " + nameOf(focused()))
        verify(inSight(page), "the first control is out of sight")
        reaches(row.row || [row.first])
    }

    /** From the first of `names`, Right and Down lead to all of them. */
    function reaches(names) {
        const found = [focused()]
        for (const from of found) {
            for (const key of [Qt.Key_Right, Qt.Key_Down]) {
                from.forceActiveFocus()
                keyClick(key)
                if (found.indexOf(focused()) < 0 && names.some(name => nameOf(focused()).startsWith(name))
                    && !found.some(item => nameOf(item) === nameOf(focused()))) found.push(focused())
            }
        }
        compare(found.map(nameOf).length, names.length, found.map(nameOf).join(" | "))
    }

    /** The button `press(id)` deletes a row, and `above` has the focus when none is left. */
    function test_the_focus_stays_near_a_row_that_is_deleted_data() {
        return [
            { tag: "users", component: security, route: "/admin/security", make: user, list: "/api/admin/users", key: "publicId", paged: true,
              press: id => "Delete: " + id + "@baander.app", ids: ["u0", "u1", "u2"], above: "Status" },
            { tag: "login blocks", component: security, route: "/admin/security?tab=login-blocks", make: block, list: "/api/admin/login-blocks",
              key: "publicId", paged: true, press: id => "Delete: 192.0.2." + id.slice(1), ids: ["b0", "b1", "b2"], above: "OAuth Clients" },
            { tag: "genres", component: library, route: "/admin/library?tab=genres", make: genre, list: "/api/genres/", key: "slug",
              press: id => "Delete: Genre 0" + id.slice(-1), ids: ["genre-0", "genre-1", "genre-2"], above: "Create Genre" },
            { tag: "downloads", component: media, route: "/admin/media?tab=downloads", make: download, list: "/api/admin/downloads", key: "id",
              press: id => "Discard the download of Film " + id.slice(1), ids: ["d0", "d1", "d2"], above: "Downloads" },
            { tag: "party rooms", component: parties, route: "/admin/parties", make: room, list: "/api/admin/party-rooms", key: "publicId",
              press: id => "Delete Room: Room " + id.slice(1), ids: ["r0", "r1", "r2"], above: "Refresh" }
        ]
    }

    function test_the_focus_stays_near_a_row_that_is_deleted(row) {
        let rows = many(3, row.make)
        const routes = { [row.list]: () => row.paged ? testCase.page(rows) : rows }
        for (const id of row.ids) routes["DELETE " + row.list.replace(/\/$/, "") + "/" + id] = () => {
            rows = rows.filter(entry => entry[row.key] !== id)
            return null
        }
        const { page } = open(row.component, row.route, routes)
        const button = id => controls(page).find(item => nameOf(item) === row.press(id))
        soon(() => button(row.ids[1]), () => controls(page).map(nameOf).join(" | "))
        waitForRendering(page)
        button(row.ids[1]).forceActiveFocus()
        for (const next of [row.press(row.ids[2]), row.press(row.ids[0]), row.above]) {
            keyClick(Qt.Key_Return)
            soon(() => /^dialog/.test(focused().objectName), () => nameOf(focused()) + " has the focus, and no dialog")
            if (nameOf(focused()) === "Cancel") keyClick(Qt.Key_Tab)
            keyClick(Qt.Key_Return)
            soon(() => nameOf(focused()) === next, () => nameOf(focused()) + " has the focus, not " + next)
        }
        compare(rows.length, 0)
    }

    function test_a_button_that_hides_with_the_list_leaves_the_focus_above() {
        let rows = many(3, block)
        const { page } = open(security, "/admin/security?tab=login-blocks", {
            "/api/admin/login-blocks": () => testCase.page(rows), "DELETE /api/admin/login-blocks": () => { rows = []; return null }
        })
        const tab = page.contentLoader.item
        tryVerify(() => tab.clearAllButton.visible)
        tab.clearAllButton.forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryVerify(() => tab.clearDialog.opened)
        tab.clearDialog.confirmButton.activate()
        tryVerify(() => !tab.clearAllButton.visible)
        soon(() => nameOf(focused()) === "OAuth Clients", () => nameOf(focused()) + " has the focus")
    }

    /** A card with the details of a row gives the focus back to the row, and to the next when the row was deleted there. */
    function test_a_detail_card_gives_the_focus_back_data() {
        return [
            { tag: "job", component: overview, route: "/admin?tab=jobs", routes: Object.assign({ "/api/monitor/jobs/j3": job(3) }, jobRoutes),
              open: "Scan 3", close: "jobsCloseDetail", back: "Scan 3" },
            { tag: "scheduled job", component: overview, route: "/admin?tab=scheduler",
              routes: { "/api/admin/scheduler/jobs": many(12, scheduled), "/api/admin/scheduler/jobs/s3": scheduled(3) },
              open: "Job 3", close: "schedulerCloseDetail", back: "Job 3" },
            { tag: "deleted job", component: overview, route: "/admin?tab=scheduler", deletes: true,
              open: "Job 3", close: "schedulerDeleteButton", back: "Job 4" },
            { tag: "recommendation job", component: analytics, route: "/admin/analytics?tab=recommendations",
              routes: { "/api/admin/recommendations/jobs": many(12, recommendation), "/api/admin/recommendations/jobs/rec0": recommendation(0) },
              open: "View: ", close: "Close", back: "View: " }
        ]
    }

    function test_a_detail_card_gives_the_focus_back(row) {
        let rows = many(12, scheduled)
        const { page } = open(row.component, row.route, row.routes || {
            "/api/admin/scheduler/jobs": () => rows, "/api/admin/scheduler/jobs/s3": scheduled(3),
            "DELETE /api/admin/scheduler/jobs/s3": () => { rows = rows.filter(entry => entry.publicId !== "s3"); return null }
        })
        const button = name => controls(page).find(item => nameOf(item).startsWith(name) || item.objectName === name)
        soon(() => button(row.open), () => controls(page).map(nameOf).join(" | "))
        waitForRendering(page)
        button(row.open).forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryVerify(() => button(row.close))
        waitForRendering(page)
        button(row.close).forceActiveFocus()
        keyClick(Qt.Key_Return)
        if (row.deletes) {
            soon(() => /^dialog/.test(focused().objectName), () => nameOf(focused()) + " has the focus")
            findChild(page, "schedulerDeleteDialog").confirmButton.activate()
        }
        soon(() => nameOf(focused()).startsWith(row.back) && inSight(page), () => nameOf(focused()) + " has the focus")
    }

    function test_a_client_that_is_revoked_leaves_the_focus_to_the_next() {
        const clients = many(3, oauthClient)
        const { page } = open(security, "/admin/security?tab=oauth-clients", {
            "/api/admin/oauth/clients": () => testCase.page(clients),
            "POST /api/admin/oauth/clients/c1/revoke": () => { clients[1].revoked = true; return clients[1] }
        })
        const button = name => controls(page).find(item => nameOf(item) === name)
        tryVerify(() => button("Revoke: App 1"))
        waitForRendering(page)
        button("Revoke: App 1").forceActiveFocus()
        keyClick(Qt.Key_Return)
        soon(() => nameOf(focused()) === "Cancel", () => nameOf(focused()) + " has the focus")
        keyClick(Qt.Key_Tab)
        keyClick(Qt.Key_Return)
        // The row stays, but nothing can be done with it any more.
        tryVerify(() => ["Revoke: App 0", "Revoke: App 2"].indexOf(nameOf(focused())) >= 0)
    }

    function test_a_library_that_is_scanned_keeps_the_focus() {
        const libraries = many(3, mediaLibrary)
        const { page } = open(library, "/admin/library", {
            "/api/libraries": () => libraries,
            "POST /api/libraries/lib1/scan": () => { libraries[1].scanStatus = "scanning"; return libraries[1] }
        })
        const button = name => controls(page).find(item => nameOf(item) === name)
        tryVerify(() => button("Scan: Library 1"))
        button("Scan: Library 1").forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryVerify(() => page.contentLoader.item.scanDialog.opened)
        page.contentLoader.item.scanDialog.confirmButton.activate()
        soon(() => nameOf(focused()) === "Detail: Library 1", () => nameOf(focused()) + " has the focus")
    }

    function test_a_blocked_sign_in_says_what_its_values_are() {
        const { page } = open(security, "/admin/security?tab=login-blocks", { "/api/admin/login-blocks": testCase.page([block(1)]) })
        const tab = page.contentLoader.item
        tryCompare(tab.blockRepeater, "count", 1)
        const row = tab.blockRepeater.itemAt(0)
        const heard = reader.read(row)
        compare(heard.role, "ListItem")
        verify(/^IP address: 192\.0\.2\.1, Email: bot@baander\.app, Blocked: .+, Field value: x, User agent: curl$/.test(heard.name), heard.name)
        compare(reader.children(row), ["Delete: 192.0.2.1"])
    }

    function test_a_provider_that_is_moved_keeps_the_focus() {
        const { page } = open(libraryDetail, "/admin/library/lib0", testCase.detailRoutes)
        const button = name => controls(page).find(item => nameOf(item) === name)
        tryVerify(() => button("Up: provider2"))
        button("Up: provider2").forceActiveFocus()
        keyClick(Qt.Key_Return)
        compare(nameOf(focused()), "Up: provider2")
        keyClick(Qt.Key_Return)
        // The first one cannot go further up.
        compare(nameOf(focused()), "Down: provider2")
        keyClick(Qt.Key_Return)
        compare(nameOf(focused()), "Down: provider2")
        compare(page.videoSettingsPanel.order.slice(0, 3), ["provider0", "provider2", "provider1"])
    }

    function test_a_table_says_its_rows_with_the_column_names() {
        const { page } = open(radio, "/admin/radio", {
            "/api/radio/stations": testCase.page([{ publicId: "s1", name: "Radio Jazz", country: "SE", genres: [], streams: [{ bitrate: 128 }] }])
        })
        const table = findChild(page, "radioStationsTable")
        tryCompare(table.rowsView, "count", 1)
        const list = reader.read(table.rowsView)
        compare([list.role, list.name], ["List", "Radio stations"])
        const row = reader.read(table.rowsView.itemAtIndex(0))
        compare(row.role, "ListItem")
        verify(row.name.startsWith("Name: Radio Jazz, Country: "), row.name)
        verify(row.name.indexOf("Bitrate: 128k, Streams: 1") > 0, row.name)
        // The texts in the row would say it all once more.
        compare(reader.children(table.rowsView.itemAtIndex(0)), [])
    }

    function test_a_part_that_folds_says_whether_it_is_open() {
        const sources = { items: [], nodes: [], channels: ["app", "security"], coverage: { complete: false, reasons: ["Node node2 did not answer."] } }
        const { page } = open(logs, "/admin/logs", { "/api/admin/logs/sources": sources,
            "/api/admin/logs/entries": { items: [], nextCursor: null, coverage: { complete: true, reasons: [] } } })
        for (const name of ["logCoverageToggle", "logsChannels"]) {
            tryVerify(() => controls(page).some(item => item.objectName === name))
            const button = controls(page).find(item => item.objectName === name)
            verify(reader.read(button).states.indexOf("expandable") >= 0)
            verify(reader.read(button).states.indexOf("expanded") < 0)
            button.activate()
            tryVerify(() => reader.read(button).states.indexOf("expanded") >= 0)
        }
    }

    function test_a_long_log_message_is_read_with_the_keyboard() {
        const record = { id: "l1", sourceId: "src0", timestamp: testCase.day, level: "error", message: "Broken", context: {}, extra: {},
            raw: "raw ".repeat(4000), node: "node1", service: "web", stream: "stdout", truncated: false }
        const { page } = open(logs, "/admin/logs", {
            "/api/admin/logs/sources": { items: [], nodes: [], channels: [], coverage: { complete: true, reasons: [] } },
            "/api/admin/logs/entries": { items: [record], nextCursor: null, coverage: { complete: true, reasons: [] } },
            "/api/admin/logs/entries/l1": record })
        const list = findChild(page, "logsMessagesList")
        tryCompare(list, "count", 1)
        list.forceActiveFocus()
        keyClick(Qt.Key_Down)
        const details = findChild(page, "logsInspectorDetails")
        tryVerify(() => details.visible && details.activeFocusOnTab)
        findChild(page, "logsInspectorHeight").control.forceActiveFocus()
        keyClick(Qt.Key_Tab)
        compare(nameOf(focused()), "Log message details")
        const shown = details.flickableItem.contentY
        keyClick(Qt.Key_Down)
        verify(details.flickableItem.contentY > shown)
    }

    function test_the_titles_of_a_page_are_headings() {
        const { page } = open(overview, "/admin?tab=jobs", testCase.jobRoutes)
        const headings = item => (item.visible && reader.read(item).role === "Heading" ? [nameOf(item)] : [])
            .concat(...Array.from(item.children).map(headings))
        tryVerify(() => headings(page).length > 4)
        for (const title of ["Monitor status", "Jobs", "Analytics", "Transport health", "Failed transport messages"])
            verify(headings(page).indexOf(title) >= 0, title + " is no heading")
    }

    /** Waits for `condition`; `message` tells what there is instead. */
    function soon(condition, message) {
        for (let tries = 0; tries < 150 && !condition(); ++tries) wait(20)
        verify(condition(), message())
    }

    function focused() { return testCase.Window.window.activeFocusItem }
    function nameOf(item) { return reader.read(item).name }

    /** The Tab stops in `item` that are there. */
    function controls(item) {
        if (!item.visible) return []
        const own = item.activeFocusOnTab ? [item] : []
        return Array.from(item.children).reduce((found, child) => found.concat(controls(child)), own)
    }

    /** Whether nothing around it cuts off the focused control. */
    function inSight(page) {
        const item = focused()
        for (let around = item.parent; around && around !== page.parent; around = around.parent) {
            if (!around.clip && !(around instanceof Flickable) && around !== page) continue
            const area = item.mapToItem(around, 0, 0, item.width, item.height)
            if (area.top < -1 || area.bottom > around.height + 1) return false
        }
        return true
    }
}
