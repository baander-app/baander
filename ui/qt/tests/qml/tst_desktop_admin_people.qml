import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The tabs of the security page read again what changed on the server, and keep unsaved choices until they are saved. */
TestCase {
    id: testCase
    name: "DesktopAdminPeople"
    when: windowShown
    width: 1280
    height: 900

    /** A read that a change causes has begun by then: the client keeps half a second between two of them. */
    readonly property int nextRead: 700

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: pageComponent; AdminSecurityPage {} }

    function open(route, routes, account) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = routes || {}
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem,
                                           { client: client, auth: account === "admin" ? server.admin : server.superAdmin, router: router })
        return { server: server, client: client, page: page, router: router, tab: page.contentLoader.item }
    }

    function test_a_tab_follows_its_family_data() {
        return [
            { tag: "users", route: "/admin/security", path: "/api/admin/users", family: "admin-users" },
            { tag: "permission", route: "/admin/security", path: "/api/admin/settings", family: "admin-settings", account: "admin" },
            { tag: "login blocks", route: "/admin/security?tab=login-blocks", path: "/api/admin/login-blocks", family: "admin-security" },
            { tag: "OAuth clients", route: "/admin/security?tab=oauth-clients", path: "/api/admin/oauth/clients", family: "admin-users" }
        ]
    }

    function test_a_tab_follows_its_family(row) {
        const { server, client } = open(row.route, {}, row.account)
        tryVerify(() => server.reads(row.path) === 1)
        client.change(["playlists"])
        wait(testCase.nextRead)
        compare(server.reads(row.path), 1)
        client.change([row.family])
        tryVerify(() => server.reads(row.path) === 2)
    }

    function test_only_the_tab_of_the_route_is_read() {
        const { server, router } = open("/admin/security?tab=login-blocks")
        tryVerify(() => server.requests.length > 0)
        const shown = server.requests.length
        // The route view keeps the page until its next event, so the page sees the route that leaves it.
        router.navigate("/music")
        wait(50)
        compare(server.reads("/api/admin/users"), 0)
        compare(server.requests.length, shown)
    }

    function test_an_emptied_last_page_shows_the_one_before_it_data() {
        return [{ tag: "/admin/security", path: "/api/admin/users", size: 50, name: "users" },
                { tag: "/admin/security?tab=login-blocks", path: "/api/admin/login-blocks", size: 25, name: "blocks" }]
    }

    function test_an_emptied_last_page_shows_the_one_before_it(row) {
        let total = row.size + 1
        const entry = index => ({ publicId: "id" + index, name: "N" + index, email: null, roles: [], createdAt: "2026-12-22T10:00:00Z" })
        const answer = query => serverPage(Array.from({ length: Math.max(0, Math.min(row.size, total - query.offset)) },
            (_, i) => entry(query.offset + i)), { total: total, limit: row.size, offset: query.offset })
        const { client, tab } = open(row.tag, { [row.path]: answer })
        tryCompare(tab, "total", total)
        tab.nextPage()
        tryVerify(() => tab[row.name].length === 1)
        total = row.size
        client.change(["admin-users", "admin-security"])
        tryVerify(() => tab[row.name].length === row.size)
        compare(tab.offset, 0)
    }

    function serverPage(data, meta) { return { ok: true, status: 200, data: { data: data, meta: meta }, error: "" } }

    function test_an_unsaved_user_setting_holds_the_read() {
        const path = "/api/admin/users/u1/settings"
        const setting = value => ({ key: "download.max_active", label: "Active downloads", type: "integer", value: value, source: "user", userEditable: false })
        const { server, client, tab } = open("/admin/security", { [path]: [setting(3)] })
        tab.openSettings({ publicId: "u1", name: "Astrid", email: null })
        tryVerify(() => tab.userSettings.length === 1)
        tab.setDraftText("download.max_active", "7")
        client.change(["admin-users"])
        wait(testCase.nextRead)
        compare(server.reads(path), 1)
        server.routes = Object.assign({}, server.routes, { ["PUT " + path + "/download.max_active"]: setting(7), [path]: [setting(9)] })
        tab.submitDraftSetting(tab.userSettings[0])
        tryVerify(() => tab.userSettings[0].value === 9)
        compare(tab.draftOf(tab.userSettings[0]), "9")
        compare(server.last("PUT", path + "/download.max_active").body.value, 7)
    }

    function test_an_unsaved_library_choice_holds_the_read() {
        const path = "/api/admin/users/u1/libraries"
        const row = (id, granted) => ({ libraryId: id, name: id, slug: id, type: "music", granted: granted })
        const { server, client, tab } = open("/admin/security", { [path]: [row("music", true), row("films", false)] })
        tab.openLibraries({ publicId: "u1", name: "Astrid", email: null })
        tryVerify(() => tab.libraryAccessRows.length === 2)
        tab.toggleLibraryAccess("films", true)
        client.change(["admin-users"])
        wait(testCase.nextRead)
        compare(server.reads(path), 1)
        compare(tab.libraryAccessRows.map(entry => entry.checked), [true, true])
        tab.toggleLibraryAccess("films", false)
        tryVerify(() => server.reads(path) === 2)
    }

    function test_library_access_that_was_not_saved_stays_chosen() {
        const path = "/api/admin/users/u1/libraries"
        const { server, tab } = open("/admin/security", {
            [path]: [{ libraryId: "films", name: "Films", granted: false }]
        })
        server.routes = Object.assign({}, server.routes, { ["PUT " + path + "/films"]: server.refusal(409, "The library is being removed.") })
        tab.openLibraries({ publicId: "u1", name: "Astrid", email: null })
        tryVerify(() => tab.libraryAccessRows.length === 1)
        tab.toggleLibraryAccess("films", true)
        tab.librariesDialog.confirmButton.activate()
        tryCompare(tab, "librariesSaveError", "Access to Films was not saved.")
        tryVerify(() => tab.librariesDialog.opened)
        compare(tab.libraryAccessRows[0].checked, true)
    }

    function test_the_language_of_the_user_that_is_shown() {
        const setting = language => [{ key: "language", label: "Language", type: "enum", value: "en", storedValue: language,
            storedValueValid: true, options: [{ value: "en", label: "English" }, { value: "de", label: "German" }] }]
        const { server, tab } = open("/admin/security", {
            "/api/admin/users/u1/settings": setting("de"), "/api/admin/users/u2/settings": setting(null)
        })
        tryCompare(tab, "loading", false)
        server.hold = true
        tab.openEdit({ publicId: "u1", name: "Astrid", email: "astrid@baander.app" })
        tab.openEdit({ publicId: "u2", name: "Bo", email: "bo@baander.app" })
        tryVerify(() => server.held.length === 2)
        server.release()
        tryCompare(tab, "editSettingsLoading", false)
        wait(50)
        compare(tab.editLanguageSelection, "__server_default__")

        // The user keeps it when the default of the server changes.
        tab.editLanguageSelection = "en"
        tab.editDialog.confirmButton.activate()
        tryCompare(tab, "actionNotice", "User updated.")
        compare(server.last("PUT", "/api/admin/users/u2/settings/language").body.value, "en")
    }

    function test_the_libraries_for_a_guest_can_be_read_again() {
        const { server, tab } = open("/admin/security")
        // The client repeats a read by itself when the failure may pass.
        server.routes = { "/api/libraries": server.refusal(422, "The libraries are unreadable.") }
        tab.openCreateGuest()
        tryCompare(tab, "guestLibrariesError", "The libraries are unreadable.")
        server.routes = { "/api/libraries": [{ publicId: "films", name: "Films" }] }
        findChild(tab, "guestLibrariesRetry").activate()
        tryVerify(() => tab.guestLibraries.length === 1)
        compare(tab.guestLibrariesError, "")
    }
}
