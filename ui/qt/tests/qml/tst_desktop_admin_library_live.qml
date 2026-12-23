import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** Duplicate groups, and the reads that keep the tabs of the library administration current. */
TestCase {
    id: testCase
    name: "DesktopAdminLibraryLive"
    when: windowShown
    width: 1280
    height: 900

    readonly property var gold: ({ publicId: "album-1", title: "Gold", year: 1992, artists: [{ name: "ABBA" }], coverImage: { publicId: "cover-1" } })
    readonly property var goldAgain: ({ publicId: "album-2", title: "Gold (Deluxe)", year: 2001, artists: [{ name: "ABBA" }], coverImage: null })

    /** A read that a change causes has begun by then: the client keeps half a second between two of them. */
    readonly property int nextRead: 700

    readonly property var tvLibrary: ({
        "/api/libraries/lib1": { publicId: "lib1", name: "Shows", type: "tv_show", slug: "shows", scanStatus: null },
        "/api/admin/metadata/providers": [{ id: "tmdb", name: "TMDB", enabled: true, configured: false }],
        "/api/admin/video-matches/libraries/lib1/provider-order": { providers: ["tmdb", "tvdb", "local"] },
        "/api/admin/library/lib1/intro-analysis": { enabled: true, seasons: [{ seasonId: "s1", seriesTitle: "Show", seasonNumber: 1 }] },
        "/api/admin/library/lib1/season/s1/intro": { episodes: [{ episodeId: "e1", placementId: "p1", episodeNumber: 1, episodeTitle: "Pilot",
            filePath: "/tv/pilot.mkv", noIntro: false, startSeconds: 10, endSeconds: 40, source: "chapter" }] }
    })

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: libraryPage; AdminLibraryPage {} }
    Component { id: detailPage; AdminLibraryDetailPage { params: ({ id: "lib1" }) } }
    Component { id: menuComponent; DesktopItemContextMenu {} }

    function group(first, second, confidence) {
        return { albumIds: [first.publicId, second.publicId], confidence: confidence, albumCount: 2, albums: [first, second] }
    }

    function open(route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = Object.assign({ "/api/libraries": [{ publicId: "lib1", name: "Music", type: "music" }] }, routes)
        const client = createClient(server)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(libraryPage, testCase.Window.window.contentItem,
                                           { api: server, client: client, auth: server.admin, router: router, width: 1280, height: 900 })
        server.watch(page)
        tryVerify(() => page.contentLoader.item !== null)
        return { server: server, client: client, router: router, page: page, tab: page.contentLoader.item }
    }

    function openDetail() {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = tvLibrary
        const client = createClient(server)
        const page = createTemporaryObject(detailPage, testCase.Window.window.contentItem, { client: client, auth: server.superAdmin })
        return { server: server, client: client, page: page }
    }

    function createClient(server) {
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        return client
    }

    function answer(server, routes) { server.routes = Object.assign({}, server.routes, routes) }

    function found(item, name) {
        const own = item.objectName === name ? [item] : []
        return Array.from(item.children).reduce((all, child) => all.concat(found(child, name)), own)
    }

    function test_a_duplicate_shows_its_cover() {
        const { tab } = open("/admin/library?tab=duplicates", { "/api/admin/albums/duplicates": [group(gold, goldAgain, 0.96)] })
        tryVerify(() => found(tab, "duplicateCover").length === 2)
        compare(found(tab, "duplicateCover").map(cover => cover.source), ["/api/images/cover-1/file", ""])
    }

    function test_a_read_of_the_video_reviews_follows_its_family_data() {
        return [
            { tag: "video reviews", path: "/api/admin/video-matches/reviews", family: "admin-metadata" },
            { tag: "libraries of the video reviews", path: "/api/libraries", family: "libraries" }
        ]
    }

    function test_a_read_of_the_video_reviews_follows_its_family(row) {
        const { server, client } = open("/admin/library?tab=metadata", {})
        tryVerify(() => server.reads(row.path) === 1)
        client.change(["playlists"])
        wait(250)
        compare(server.reads(row.path), 1)
        client.change([row.family])
        tryVerify(() => server.reads(row.path) === 2)
    }

    function test_a_merge_elsewhere_removes_the_group() {
        const { server, client, tab } = open("/admin/library?tab=duplicates", { "/api/admin/albums/duplicates": [group(gold, goldAgain, 0.96)] })
        tryCompare(tab, "totalDuplicates", 1)
        server.routes = Object.assign({}, server.routes, { "/api/admin/albums/duplicates": [] })
        client.change(["admin-metadata"])
        tryCompare(tab, "totalDuplicates", 0)
    }

    function test_an_album_in_the_route_shows_its_duplicates() {
        const { server, router, tab } = open("/admin/library?tab=duplicates&album=album-2", {
            "/api/albums/album-2/duplicates": [group(gold, goldAgain, 0.8)],
            "/api/admin/albums/duplicates": []
        })
        tryCompare(tab, "totalDuplicates", 1)
        compare(server.reads("/api/albums/album-2/duplicates"), 1)
        compare(server.reads("/api/admin/albums/duplicates"), 0)
        findChild(tab, "duplicatesShowAll").activate()
        tryCompare(tab, "totalDuplicates", 0)
        compare(router.route, "/admin/library?tab=duplicates")
        compare(server.last("GET", "/api/admin/albums/duplicates").query.libraryId, "lib1")
    }

    function test_a_refresh_reads_every_page_that_is_shown() {
        const review = id => ({ albumPublicId: id, title: "Album " + id, reason: "low_score", bestScore: 60, checkedAt: "2026-12-22T10:00:00Z" })
        const pages = { "": { items: Array.from({ length: 50 }, (_, i) => review("a" + i)), next_cursor: "two", has_next_page: true },
            two: { items: [review("b0")], next_cursor: null, has_next_page: false } }
        const { server, client, tab } = open("/admin/library?tab=metadata", { "/api/admin/metadata/match/reviews": query => pages[query.cursor || ""] })
        tryVerify(() => tab.reviews.length === 50)
        tab.loadMoreReviewsButton.activate()
        tryVerify(() => tab.reviews.length === 51)
        verify(!tab.loadMoreReviewsButton.visible)
        const last = tab.matchReviewRepeater.itemAt(50)
        pages.two = { items: [review("b0"), review("b1")], next_cursor: null, has_next_page: false }
        client.change(["admin-metadata"])
        tryVerify(() => tab.reviews.length === 52)
        verify(tab.matchReviewRepeater.itemAt(50) === last)
        answer(server, { "/api/admin/metadata/match/reviews": server.refusal(500, "Down") })
        const reads = server.reads("/api/admin/metadata/match/reviews")
        client.change(["admin-metadata"])
        tryVerify(() => server.reads("/api/admin/metadata/match/reviews") > reads)
        wait(50)
        compare(tab.reviews.length, 52)
    }

    function test_a_refused_provider_change_leaves_the_switch() {
        const { server, tab } = open("/admin/library?tab=metadata", {
            "/api/admin/metadata/providers": [{ id: "tmdb", name: "TMDB", enabled: true, configured: true }],
            "PATCH /api/admin/metadata/providers/tmdb": server => ({ ok: false, status: 409, data: null, error: "Busy" })
        })
        tryVerify(() => findChild(tab, "metadataProviderSwitch-tmdb") !== null)
        const toggle = findChild(tab, "metadataProviderSwitch-tmdb")
        toggle.toggle()
        tryCompare(tab, "providerError", "Could not change TMDB. Busy")
        compare(toggle.checked, true)
        server.routes = Object.assign({}, server.routes, { "PATCH /api/admin/metadata/providers/tmdb": { id: "tmdb", name: "TMDB", enabled: false, configured: true } })
        toggle.toggle()
        tryCompare(toggle, "checked", false)
        compare(tab.providerError, "")
    }

    function test_the_match_dialog_follows_the_files_of_its_page() {
        const file = id => ({ publicId: id, path: "/tv/" + id + ".mkv", episodePublicIds: [], extraKind: null })
        const pages = { 1: { items: [file("one")], hasNextPage: true }, 2: { items: [file("two")], hasNextPage: false } }
        const path = "/api/admin/video-matches/series/s1/candidates"
        const { server, client, tab } = open("/admin/library?tab=metadata", { [path]: query => ({ view: "choices", files: pages[query.page] }) })
        const dialog = tab.videoMatchSection.videoMatchDialog
        dialog.openWith({ kind: "file", publicId: "two", ownerKind: "series", ownerPublicId: "s1", title: "Show" })
        tryVerify(() => dialog.fileChoices !== null)
        dialog.loadFiles(2)
        tryVerify(() => findChild(dialog.contentItem, "videoMatchAssignFileButton-two") !== null)
        compare(findChild(dialog.contentItem, "videoMatchAssignFileButton-two").text, "Edit assignment")
        pages[2] = { items: [file("two"), file("three")], hasNextPage: false }
        const reads = server.reads(path)
        client.change(["admin-metadata"])
        tryVerify(() => dialog.fileChoices.files.items.length === 2)
        compare(server.reads(path), reads + 1)
        compare(server.last("GET", path).query.page, 2)
    }

    function test_the_genre_tree_puts_children_below_their_parent() {
        const { server, client, tab } = open("/admin/library?tab=genres", { "/api/genres/": [
            { publicId: "punk", name: "Punk", slug: "punk", parentId: "rock" }, { publicId: "jazz", name: "Jazz", slug: "jazz", parentId: null },
            { publicId: "rock", name: "Rock", slug: "rock", parentId: null }, { publicId: "x", name: "X", slug: "x", parentId: "y" },
            { publicId: "y", name: "Y", slug: "y", parentId: "x" }] })
        tryCompare(tab.genreList, "count", 5)
        tab.setView("tree")
        compare(tab.entries.map(entry => entry.publicId + entry.depth), ["jazz0", "rock0", "punk1", "x0", "y1"])
        tab.openEdit(tab.genres[0])
        const reads = server.reads("/api/genres/")
        client.change(["admin-metadata"])
        wait(testCase.nextRead)
        compare(server.reads("/api/genres/"), reads)
        tab.genreDialog.close()
        tryVerify(() => server.reads("/api/genres/") === reads + 1)
    }

    function test_only_the_tab_of_the_route_is_read() {
        const { server, router } = open("/admin/library?tab=lyrics")
        tryVerify(() => server.requests.length > 0)
        const shown = server.requests.length
        // The route view keeps the page until its next event, so the page sees the route that leaves it.
        router.navigate("/music")
        wait(50)
        compare(server.reads("/api/libraries"), 0)
        compare(server.requests.length, shown)
    }

    function test_a_library_that_was_scanned_shows_the_outcome() {
        const library = status => [{ publicId: "lib1", name: "Music", type: "music", scanStatus: status }]
        const { server, tab } = open("/admin/library", { "/api/libraries": library("scanning") })
        tryVerify(() => tab.anyScanning)
        verify(!tab.scanAllButton.enabled)
        answer(server, { "/api/libraries": library("completed") })
        tryVerify(() => !tab.anyScanning)
        verify(tab.scanAllButton.enabled)
    }

    function test_an_open_library_form_keeps_what_was_typed() {
        const library = (name, sortOrder) => ({ publicId: "lib1", name: name, sortOrder: sortOrder, type: "music" })
        const { server, client, tab } = open("/admin/library", { "/api/libraries": [library("Music", 1)], "/api/libraries/lib1": library("Albums", 4) })
        tryVerify(() => tab.libraries.length === 1)
        server.hold = true
        tab.openEdit(tab.libraries[0])
        tryVerify(() => server.held.length === 1)
        tab.editName = "My music"
        server.release()
        tryCompare(tab, "editSortOrder", "4")
        compare(tab.editName, "My music")
        answer(server, { "/api/libraries": [library("Songs", 9)] })
        client.change(["libraries"])
        tryVerify(() => tab.libraries[0].name === "Songs")
        compare(tab.editName, "My music")
        compare(tab.editSortOrder, "4")
    }

    function test_a_late_answer_stays_out_of_the_form_of_another_library() {
        const library = (id, name) => ({ publicId: id, name: name, sortOrder: 1, type: "music" })
        const { server, tab } = open("/admin/library", { "/api/libraries": [library("lib1", "Music"), library("lib2", "Films")],
            "/api/libraries/lib1": server => ({ ok: false, status: 404, data: null, error: "Gone" }), "/api/libraries/lib2": library("lib2", "Films") })
        tryVerify(() => tab.libraries.length === 2)
        server.hold = true
        tab.openEdit(tab.libraries[0])
        tryVerify(() => server.held.length === 1)
        tab.editDialog.reject()
        tab.openEdit(tab.libraries[1])
        tryVerify(() => server.held.length === 2)
        server.release()
        wait(50)
        verify(!tab.editUnavailable)
        compare(tab.editName, "Films")
    }

    function test_an_unsaved_provider_order_holds_the_read() {
        const path = "/api/admin/video-matches/libraries/lib1/provider-order"
        const { server, client, page } = openDetail()
        const panel = page.videoSettingsPanel
        tryVerify(() => panel.order.length === 3)
        tryVerify(() => panel.providerStatus("tmdb") === "Key not configured")
        compare(panel.providerStatus("tvdb"), "Status unavailable")
        panel.move(0, 1)
        client.change(["admin-metadata"])
        wait(testCase.nextRead)
        compare(server.reads(path), 1)
        compare(panel.order, ["tvdb", "tmdb", "local"])
        answer(server, { [path]: { providers: ["local", "tmdb", "tvdb"] } })
        panel.resetOrder()
        tryVerify(() => panel.order[0] === "local")
        verify(!panel.changed)
    }

    function test_a_refused_intro_correction_shows_the_saved_values() {
        const path = "/api/admin/library/lib1/season/s1/intro"
        const { server, page } = openDetail()
        const panel = page.introAnalysisPanel
        tryVerify(() => panel.episodes.length === 1)
        panel.openCorrection(panel.episodes[0])
        panel.editStart = "2"
        const saved = Object.assign({}, panel.episodes[0], { startSeconds: 12, endSeconds: 44, source: "manual" })
        answer(server, { [path]: { episodes: [saved] }, ["PUT " + path + "/e1/placements/p1"]: server.refusal(409, "Changed by another administrator") })
        panel.submitCorrection()
        tryCompare(panel, "editStart", "12")
        compare(panel.editEnd, "44")
        compare(panel.correctError, "Changed by another administrator")
        answer(server, { [path]: { episodes: [] } })
        panel.submitCorrection()
        tryVerify(() => panel.correctError.indexOf("no longer linked") > 0)
        verify(!panel.correctionDialog.confirmButton.enabled)
    }

    function test_an_administrator_finds_duplicates_from_the_album_menu_data() {
        return [{ tag: "administrator", isAdmin: true }, { tag: "member", isAdmin: false }]
    }

    function test_an_administrator_finds_duplicates_from_the_album_menu(row) {
        const server = createTemporaryObject(serverComponent, testCase)
        const router = createTemporaryObject(routerComponent, testCase, { route: "/music/albums", entries: ["/music/albums"] })
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem,
                                           { api: server, auth: { isAdmin: row.isAdmin }, router: router })
        menu.openFor(10, 10, "album", gold)
        compare(menu.buildModel().some(entry => entry.id === "duplicates"), row.isAdmin)
        if (!row.isAdmin) return
        menu.trigger("duplicates")
        compare(router.route, "/admin/library?tab=duplicates&album=album-1")
        menu.openFor(10, 10, "song", { publicId: "song-1", title: "Waterloo" })
        verify(!menu.buildModel().some(entry => entry.id === "duplicates"))
    }
}
