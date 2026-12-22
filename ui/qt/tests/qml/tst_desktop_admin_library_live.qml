import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell

/** Duplicate groups, and the reads that keep the tabs of the library administration current. */
TestCase {
    id: testCase
    name: "DesktopAdminLibraryLive"
    when: windowShown
    width: 1280
    height: 900

    readonly property var gold: ({ publicId: "album-1", title: "Gold", year: 1992, artists: [{ name: "ABBA" }], coverImage: { publicId: "cover-1" } })
    readonly property var goldAgain: ({ publicId: "album-2", title: "Gold (Deluxe)", year: 2001, artists: [{ name: "ABBA" }], coverImage: null })

    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: libraryPage; AdminLibraryPage {} }
    Component { id: menuComponent; DesktopItemContextMenu {} }

    function group(first, second, confidence) {
        return { albumIds: [first.publicId, second.publicId], confidence: confidence, albumCount: 2, albums: [first, second] }
    }

    function open(route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = Object.assign({ "/api/libraries": [{ publicId: "lib1", name: "Music", type: "music" }] }, routes)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(libraryPage, testCase.Window.window.contentItem,
                                           { api: server, auth: server.admin, router: router, width: 1280, height: 900 })
        server.watch(page)
        tryVerify(() => page.contentLoader.item !== null)
        return { server: server, router: router, page: page, tab: page.contentLoader.item }
    }

    function found(item, name) {
        const own = item.objectName === name ? [item] : []
        return Array.from(item.children).reduce((all, child) => all.concat(found(child, name)), own)
    }

    function test_a_duplicate_shows_its_cover() {
        const { tab } = open("/admin/library?tab=duplicates", { "/api/admin/albums/duplicates": [group(gold, goldAgain, 0.96)] })
        tryVerify(() => found(tab, "duplicateCover").length === 2)
        compare(found(tab, "duplicateCover").map(cover => cover.source), ["/api/images/cover-1/file", ""])
    }

    function test_a_merge_elsewhere_removes_the_group() {
        const { server, tab } = open("/admin/library?tab=duplicates", { "/api/admin/albums/duplicates": [group(gold, goldAgain, 0.96)] })
        tryCompare(tab, "totalDuplicates", 1)
        server.routes = Object.assign({}, server.routes, { "/api/admin/albums/duplicates": [] })
        server.live.changed(["admin-metadata"])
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
        const { server, tab } = open("/admin/library?tab=metadata", { "/api/admin/metadata/match/reviews": query => pages[query.cursor || ""] })
        tryVerify(() => tab.reviews.length === 50)
        tab.loadMoreReviewsButton.activate()
        tryVerify(() => tab.reviews.length === 51)
        verify(!tab.loadMoreReviewsButton.visible)
        const last = tab.matchReviewRepeater.itemAt(50)
        pages.two = { items: [review("b0"), review("b1")], next_cursor: null, has_next_page: false }
        server.live.changed(["admin-metadata"])
        tryVerify(() => tab.reviews.length === 52)
        verify(tab.matchReviewRepeater.itemAt(50) === last)
        server.routes = Object.assign({}, server.routes, { "/api/admin/metadata/match/reviews": server.refusal(500, "Down") })
        server.live.changed(["admin-metadata"])
        wait(300)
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
        const { server, tab } = open("/admin/library?tab=metadata", { [path]: query => ({ view: "choices", files: pages[query.page] }) })
        const dialog = tab.videoMatchSection.videoMatchDialog
        dialog.openWith({ kind: "file", publicId: "two", ownerKind: "series", ownerPublicId: "s1", title: "Show" })
        server.watch(dialog.contentItem)
        tryVerify(() => dialog.fileChoices !== null)
        dialog.loadFiles(2)
        tryVerify(() => findChild(dialog.contentItem, "videoMatchAssignFileButton-two") !== null)
        compare(findChild(dialog.contentItem, "videoMatchAssignFileButton-two").text, "Edit assignment")
        pages[2] = { items: [file("two"), file("three")], hasNextPage: false }
        const reads = server.reads(path)
        server.live.changed(["admin-metadata"])
        tryVerify(() => dialog.fileChoices.files.items.length === 2)
        compare(server.reads(path), reads + 1)
        compare(server.last("GET", path).query.page, 2)
    }

    function test_the_genre_tree_puts_children_below_their_parent() {
        const { server, tab } = open("/admin/library?tab=genres", { "/api/genres/": [
            { publicId: "punk", name: "Punk", slug: "punk", parentId: "rock" }, { publicId: "jazz", name: "Jazz", slug: "jazz", parentId: null },
            { publicId: "rock", name: "Rock", slug: "rock", parentId: null }, { publicId: "x", name: "X", slug: "x", parentId: "y" },
            { publicId: "y", name: "Y", slug: "y", parentId: "x" }] })
        tryCompare(tab.genreList, "count", 5)
        tab.setView("tree")
        compare(tab.entries.map(entry => entry.publicId + entry.depth), ["jazz0", "rock0", "punk1", "x0", "y1"])
        tab.openEdit(tab.genres[0])
        const reads = server.reads("/api/genres/")
        server.live.changed(["admin-metadata"])
        wait(300)
        compare(server.reads("/api/genres/"), reads)
        tab.genreDialog.close()
        tryVerify(() => server.reads("/api/genres/") === reads + 1)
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
