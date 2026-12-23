import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopLivePages"
    when: windowShown
    width: 1440
    height: 900

    readonly property Item host: testCase.Window.window ? testCase.Window.window.contentItem : null

    Component {
        id: liveComponent
        QtObject {
            property string state: "current"
            property bool ready: true
            property var families: ["playlists", "activity", "notifications"]
            signal changed(var families)
        }
    }

    Component {
        id: apiComponent
        QtObject {
            id: api
            property var routes: ({})
            property var requests: []
            property bool hold: false
            property var held: []

            function send(method, path, body, query, callback) {
                api.requests.push(method + " " + path)
                const route = api.routes[method + " " + path]
                const response = route === undefined ? testCase.failure(404, "No route " + method + " " + path)
                    : (typeof route === "function" ? route(body, query) : route)
                if (api.hold) api.held.push(() => callback(response))
                else callback(response)
            }
            function release() {
                const answers = api.held
                api.held = []
                for (const answer of answers) answer()
            }
            function count(request) { return api.requests.filter(entry => entry === request).length }
            function get(path, callback) { api.send("GET", path, {}, {}, callback) }
            function getWithQuery(path, query, callback) { api.send("GET", path, {}, query, callback) }
            function post(path, body, callback) { api.send("POST", path, body, {}, callback) }
            function put(path, body, callback) { api.send("PUT", path, body, {}, callback) }
            function patch(path, body, callback) { api.send("PATCH", path, body, {}, callback) }
            function remove(path, body, callback) { api.send("DELETE", path, body, {}, callback) }
        }
    }

    Component { id: playlistsComponent; MusicPlaylistsPage { anchors.fill: parent } }
    Component { id: playlistComponent; MusicPlaylistDetailPage { anchors.fill: parent } }
    Component { id: favoritesComponent; MusicFavoritesPage { anchors.fill: parent } }
    Component { id: homeComponent; MusicHomePage { anchors.fill: parent } }
    Component { id: albumsComponent; MusicAlbumsPage { anchors.fill: parent } }
    Component { id: albumComponent; MusicAlbumDetailPage { anchors.fill: parent } }
    Component { id: artistComponent; MusicArtistDetailPage { anchors.fill: parent } }
    Component { id: songComponent; MusicSongDetailPage { anchors.fill: parent } }
    Component { id: genresComponent; MusicGenresPage { anchors.fill: parent } }
    Component { id: songsComponent; MusicSongsPage { anchors.fill: parent } }
    Component { id: browseComponent; MusicBrowsePage { anchors.fill: parent } }
    Component { id: shellComponent; DesktopShell { anchors.fill: parent } }

    function ok(data) {
        return { ok: true, status: 200, data: JSON.parse(JSON.stringify(data)), error: "", retryAfterSeconds: 0 }
    }

    function failure(status, error) {
        return { ok: false, status: status, data: null, error: error, retryAfterSeconds: 0 }
    }

    function makeLive() { return createTemporaryObject(liveComponent, testCase) }

    function makeApi(routes) {
        const api = createTemporaryObject(apiComponent, testCase)
        // As an initial property, a route's arrays would arrive as lists that are not JS arrays.
        api.routes = routes
        return api
    }

    function makeClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        return client
    }

    function makePage(component, client, properties) {
        const page = createTemporaryObject(component, testCase.host, Object.assign({
            client: client, auth: { publicId: "viewer1" }
        }, properties || {}))
        verify(page !== null)
        tryCompare(page, "state", "ready")
        return page
    }

    function type(field, text) {
        field.focusInput()
        for (const letter of text) keyClick(letter)
        compare(field.text, text)
    }

    function playlist(id, name) {
        return { publicId: id, ownerPublicId: "viewer1", collaboratorPublicIds: [], name: name, description: null,
                 isPublic: false, isCollaborative: false, isSmart: false, songCount: 0 }
    }

    function song(id) {
        return { publicId: id, title: "Song " + id, artistName: "Artist", albumName: "Album", available: true, length: 60 }
    }

    /** The live session and the client, which pages find under these names. */
    property var desktopLive: null
    property var desktopApi: null
    property var desktopClient: null

    Component { id: clientComponent; ScriptedClient {} }

    function cleanup() {
        testCase.desktopLive = null
        testCase.desktopClient = null
        testCase.desktopApi = null
    }

    function test_music_pages_follow_their_families_data() {
        const browse = (view, families) => ({ tag: "browse " + view, page: browseComponent, query: { view: view }, families: families })
        return [
            { tag: "home", page: homeComponent, families: {
                catalog: ["/api/albums/"], activity: ["/api/activity/history"], playlists: ["/api/playlists/"],
                recommendations: ["/api/recommendations/for-you"], radio: ["/api/radio/starred"] } },
            { tag: "albums", page: albumsComponent, families: { catalog: ["/api/albums/", "/api/genres/"] } },
            { tag: "album", page: albumComponent, families: {
                catalog: ["/api/albums/item1", "/api/albums/item1/duplicates"], activity: ["/api/user/albums/loved/state"] } },
            { tag: "artist", page: artistComponent, families: {
                catalog: ["/api/artists/item1", "/api/albums/", "/api/artists/item1/person"],
                activity: ["/api/user/artists/loved/state"] } },
            { tag: "song", page: songComponent, families: {
                catalog: ["/api/songs/item1"], activity: ["/api/user/songs/loved/state"] } },
            { tag: "genres", page: genresComponent, families: { catalog: ["/api/genres/"] } },
            { tag: "songs", page: songsComponent, families: {
                catalog: ["/api/genres/", "/api/artists/", "/api/albums/", "/api/songs/"] } },
            browse("grid", { catalog: ["/api/albums/"] }),
            browse("list", { catalog: ["/api/songs/"] }),
            browse("timeline", { catalog: ["/api/albums/"] }),
            browse("activity", { activity: ["/api/activity/history"] }),
            browse("discover", { recommendations: ["/api/recommendations/"] })
        ]
    }

    function test_music_pages_follow_their_families(data) {
        const paths = Object.values(data.families).reduce((all, some) => all.concat(some), [])
        const routes = {}
        for (const path of paths) {
            routes["GET " + path] = ok(path.includes("item1") ? { publicId: "item1", title: "Item" } : { data: [], meta: { total: 0 } })
        }
        const api = makeApi(routes)
        testCase.desktopApi = api
        const live = makeLive()
        live.families = Object.keys(data.families)
        testCase.desktopLive = live
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        testCase.desktopClient = client
        const page = createTemporaryObject(data.page, testCase.host, {
            auth: { publicId: "viewer1", isAdmin: true }, router: { query: data.query || {} }, params: { publicId: "item1" }
        })
        verify(page !== null)
        for (const path of paths) tryVerify(() => api.count("GET " + path) > 0, 1000, path)
        wait(150)
        for (const family of live.families) {
            const before = data.families[family].map(path => api.count("GET " + path))
            live.changed([family])
            client.change([family])
            data.families[family].forEach((path, i) => tryVerify(() => api.count("GET " + path) > before[i], 1500, family + " " + path))
        }
    }

    function test_the_playlists_list_follows_changes_quietly() {
        const path = "GET /api/playlists/"
        let rows = [playlist("pl1", "Road Trip")]
        const api = makeApi({ [path]: () => ok({ data: rows, meta: { total: rows.length } }) })
        const client = makeClient(api)
        const page = makePage(playlistsComponent, client)
        page.openCreateForm()
        page.newName = "Half typed"
        compare(api.count(path), 1)

        const shown = page.playlistsColumn.children[0]
        client.change(["playlists"])
        tryVerify(() => api.count(path) === 2)
        verify(page.playlistsColumn.children[0] === shown, "equal data must keep the rows")

        rows = [playlist("pl1", "Road Trip"), playlist("pl2", "Added elsewhere")]
        api.hold = true
        client.change(["playlists"])
        tryVerify(() => api.held.length === 1)
        compare(page.state, "ready")
        api.hold = false
        api.release()
        tryVerify(() => page.playlists.length === 2)
        compare(page.newName, "Half typed")
        verify(page.showCreate)

        api.routes = { [path]: failure(503, "Busy") }
        client.change(["playlists"])
        tryVerify(() => api.count(path) === 4)
        compare(page.state, "ready")
        compare(page.playlists.length, 2)
        api.routes = { [path]: ok({ data: [], meta: { total: 0 } }) }
        tryCompare(page, "state", "empty")

        page.visible = false
        client.change(["playlists"])
        wait(250)
        compare(api.count(path), 5)
        page.visible = true
        tryVerify(() => api.count(path) === 6)

        api.routes = { [path]: failure(403, "Not allowed") }
        client.change(["playlists"])
        tryCompare(page, "state", "error")
        compare(page.playlists.length, 0)
    }

    function test_the_playlist_page_follows_changes_quietly() {
        const path = "GET /api/playlists/pl1"
        const data = Object.assign(playlist("pl1", "Road Trip"), { revision: "r1", songs: [] })
        for (let i = 0; i < 60; ++i) data.songs.push(song("s" + i))
        const api = makeApi({ [path]: () => ok({ data: data }) })
        const client = makeClient(api)
        const page = makePage(playlistComponent, client, { params: { publicId: "pl1" } })
        tryVerify(() => page.contentScroll.flickableItem.contentHeight > page.contentScroll.height)
        page.contentScroll.flickableItem.contentY = 200

        data.name = "Renamed"
        data.revision = "r2"
        data.songs = data.songs.slice(1)
        client.change(["playlists"])
        tryCompare(page, "playlistName", "Renamed")
        compare(page.state, "ready")
        compare(page.songs.length, 59)
        compare(page.revision, "r2")
        wait(50)
        compare(page.contentScroll.flickableItem.contentY, 200)

        api.routes = { [path]: failure(404, "Playlist not found") }
        client.change(["playlists"])
        tryCompare(page, "state", "error")
        compare(page.songs.length, 0)
    }

    function test_a_read_from_before_a_reorder_does_not_undo_it() {
        const path = "GET /api/playlists/pl1"
        const data = Object.assign(playlist("pl1", "Road Trip"), { revision: "r1", songs: [song("a"), song("b")] })
        const api = makeApi({
            [path]: () => ok({ data: data }),
            "POST /api/playlists/pl1/reorder": () => {
                data.songs = [song("b"), song("a")]
                data.revision = "r2"
                return ok({ data: { revision: "r2" } })
            }
        })
        const client = makeClient(api)
        const page = makePage(playlistComponent, client, { params: { publicId: "pl1" } })
        api.hold = true
        client.change(["playlists"])
        tryVerify(() => api.held.length === 1)
        const early = api.held.shift()
        page.reorderSong(0, 1)
        client.change(["playlists"])
        wait(700)
        compare(api.held.length, 1)
        api.release()
        tryVerify(() => page.songs[0].publicId === "b")
        compare(page.revision, "r2")
        early()
        wait(50)
        compare(page.songs[0].publicId, "b")
        compare(page.revision, "r2")
        tryVerify(() => api.held.length === 1)
        api.release()
        wait(50)
        compare(page.songs[0].publicId, "b")
        compare(page.revision, "r2")
    }

    function test_an_open_playlist_edit_keeps_the_draft_and_offers_the_new_version() {
        const path = "GET /api/playlists/pl1"
        const data = Object.assign(playlist("pl1", "Road Trip"), { revision: "r1", songs: [] })
        const saved = []
        const api = makeApi({
            [path]: () => ok({ data: data }),
            "PATCH /api/playlists/pl1": body => { saved.push(body); return ok({ data: data }) }
        })
        const client = makeClient(api)
        const page = makePage(playlistComponent, client, { params: { publicId: "pl1" } })
        const dialog = page.editDialog
        page.openEdit()
        tryCompare(dialog, "opened", true)

        // An untouched form follows the server.
        data.name = "Renamed once"
        client.change(["playlists"])
        tryCompare(dialog, "name", "Renamed once")
        verify(!dialog.conflict)

        type(dialog.nameField, "mine")
        data.description = "From elsewhere"
        client.change(["playlists"])
        tryCompare(dialog, "conflict", true)
        verify(dialog.conflictNotice.visible)
        compare(dialog.name, "mine")
        compare(dialog.description, "")
        verify(!dialog.saveButton.enabled)

        dialog.keepEditsButton.activate()
        verify(!dialog.conflict)
        compare(dialog.name, "mine")
        verify(dialog.saveButton.enabled)

        data.name = "Renamed twice"
        client.change(["playlists"])
        tryCompare(dialog, "conflict", true)
        dialog.useServerButton.activate()
        verify(!dialog.conflict)
        compare(dialog.nameField.text, "Renamed twice")
        compare(dialog.descriptionField.text, "From elsewhere")
        dialog.save()
        tryVerify(() => saved.length === 1)
        compare(saved[0].name, "Renamed twice")
        compare(saved[0].description, "From elsewhere")
    }

    function test_the_playlists_list_offers_the_new_version_to_its_edit_dialog() {
        const path = "GET /api/playlists/"
        let rows = [playlist("pl0", "Other"), playlist("pl1", "Road Trip")]
        const api = makeApi({ [path]: () => ok({ data: rows, meta: { total: rows.length } }) })
        const client = makeClient(api)
        const page = makePage(playlistsComponent, client)
        page.openEdit(page.playlists[1])
        tryCompare(page.editDialog, "opened", true)
        type(page.editDialog.nameField, "mine")
        rows = [playlist("pl1", "Renamed")]
        client.change(["playlists"])
        tryCompare(page.editDialog, "conflict", true)
        compare(page.editDialog.name, "mine")
        page.editDialog.close()
    }

    function test_favorites_follow_changes_on_the_shown_tab_and_page() {
        const songs = "GET /api/user/songs/loved"
        const albums = "GET /api/user/albums/loved"
        let total = 50
        const pageOf = query => {
            const last = Math.max(1, Math.ceil(total / 48))
            const first = (query.page - 1) * 48
            const rows = []
            for (let i = first; i < Math.min(total, first + 48); ++i) rows.push(song("s" + i))
            return ok({ data: rows, meta: { current_page: query.page, last_page: last, total: total } })
        }
        const api = makeApi({
            [songs]: (body, query) => pageOf(query),
            [albums]: ok({ data: [{ publicId: "al1", title: "Loved Album" }], meta: { current_page: 1, last_page: 1, total: 1 } })
        })
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        const page = createTemporaryObject(favoritesComponent, testCase.host, { client: client, auth: { publicId: "viewer1" } })
        tryCompare(page, "state", "ready")
        page.changePage(1)
        tryVerify(() => page.items.length === 2)

        total = 51
        client.change(["activity"])
        tryVerify(() => page.items.length === 3)
        compare(page.state, "ready")
        compare(page.pageNumber, 2)

        // The page that was shown no longer exists.
        total = 48
        client.change(["activity"])
        tryCompare(page, "pageNumber", 1)
        compare(page.items.length, 48)
        compare(page.lastPage, 1)

        // An answer for a tab the user has left is dropped.
        api.hold = true
        client.change(["activity"])
        tryVerify(() => api.held.length === 1)
        page.selectTab("albums")
        tryVerify(() => api.held.length === 2)
        api.release()
        tryVerify(() => page.items.length === 1)
        compare(page.items[0].publicId, "al1")
    }

    function shellRoutes(notifications) {
        return {
            "GET /api/notifications/unread-count": () => ok({ count: notifications.rows.filter(row => !row.isRead).length }),
            "GET /api/notifications/": (body, query) => {
                const first = query && query.cursor ? Number(query.cursor) : 0
                const next = first + notifications.pageSize
                return ok({ data: notifications.rows.slice(first, next),
                            nextCursor: next < notifications.rows.length ? String(next) : null })
            },
            "PATCH /api/notifications/read-all": () => {
                notifications.rows = notifications.rows.map(row => Object.assign({}, row, { isRead: true }))
                return ok({ marked: true })
            }
        }
    }

    function notification(id) {
        return { publicId: id, title: "Title " + id, body: null, isRead: false, createdAt: "2026-12-19T08:00:00+00:00" }
    }

    function makeShell(api, live, client) {
        const shell = createTemporaryObject(shellComponent, testCase.host, {
            api: api, live: live, client: client, auth: { authenticated: true }
        })
        verify(shell !== null)
        return shell
    }

    function test_the_bell_and_its_open_panel_follow_notifications() {
        const server = { pageSize: 50, rows: [notification("n1")] }
        const api = makeApi(shellRoutes(server))
        const client = makeClient(api)
        const live = makeLive()
        const shell = makeShell(api, live, client)
        tryCompare(shell.sidebar, "unreadCount", 1)
        const list = "GET /api/notifications/"

        server.rows = [notification("n2"), notification("n1")]
        client.change(["notifications", "admin-alerts"])
        tryCompare(shell.sidebar, "unreadCount", 2)
        compare(api.count(list), 0)

        shell.notificationCenter.openPanel()
        tryCompare(shell.notificationsPanel.notificationsRepeater, "count", 2)
        server.rows = [notification("n3"), notification("n2"), notification("n1")]
        client.change(["notifications"])
        tryCompare(shell.notificationsPanel.notificationsRepeater, "count", 3)
        tryCompare(shell.sidebar, "unreadCount", 3)
        const row = shell.notificationsPanel.notificationsRepeater.itemAt(0)
        const reads = api.count(list)
        client.change(["notifications"])
        tryVerify(() => api.count(list) === reads + 1)
        verify(shell.notificationsPanel.notificationsRepeater.itemAt(0) === row, "equal data must keep the rows")
    }

    function test_a_live_read_keeps_the_loaded_notification_pages() {
        const server = { pageSize: 2, rows: ["n5", "n4", "n3", "n2", "n1"].map(notification) }
        const api = makeApi(shellRoutes(server))
        const client = makeClient(api)
        const live = makeLive()
        const shell = makeShell(api, live, client)
        const center = shell.notificationCenter
        center.openPanel()
        tryVerify(() => center.notifications.length === 2)
        center.read.more()
        tryVerify(() => center.notifications.length === 4)
        server.rows = [notification("n6")].concat(server.rows)
        client.change(["notifications"])
        tryVerify(() => center.notifications[0].publicId === "n6")
        compare(center.notifications.map(row => row.publicId).join(" "), "n6 n5 n4 n3")
        verify(!center.read.complete)

        // A page the user asks for is not lost to a change that arrives meanwhile.
        const list = "GET /api/notifications/"
        const reads = api.count(list)
        api.hold = true
        center.read.more()
        tryVerify(() => api.held.length === 1)
        client.change(["notifications"])
        wait(250)
        compare(api.count(list), reads + 1)
        api.release()
        api.hold = false
        tryVerify(() => center.notifications.length === 6)
        verify(center.read.complete)
    }

    function test_a_long_outage_is_reported_and_cleared_on_recovery() {
        const server = { pageSize: 50, rows: [notification("n1")] }
        const api = makeApi(shellRoutes(server))
        const client = makeClient(api)
        const live = makeLive()
        const shell = makeShell(api, live, client)
        tryCompare(shell.sidebar, "unreadCount", 1)
        compare(shell.liveOutage.noticeAfter, 15000)
        compare(shell.liveOutage.entryAfter, 120000)
        shell.liveOutage.interval = 20
        shell.liveOutage.noticeAfter = 100
        shell.liveOutage.entryAfter = 400
        const notices = () => {
            let found = 0
            for (let i = 0; i < shell.toasts.count; ++i) {
                if (shell.toasts.toastModel.get(i).toastText.startsWith("Live updates unavailable")) ++found
            }
            return found
        }

        live.state = "connecting"
        wait(200)
        compare(notices(), 0)
        live.state = "degraded"
        compare(notices(), 0)
        tryVerify(() => notices() === 1)
        compare(shell.toasts.toastModel.get(0).toastKind, "warning")
        compare(shell.notificationCenter.outage, null)
        tryVerify(() => shell.notificationCenter.outage !== null)
        compare(notices(), 1)
        compare(shell.sidebar.unreadCount, 2)
        shell.notificationCenter.openPanel()
        verify(shell.notificationsPanel.outageRow.visible)
        shell.notificationsPanel.outageRow.activate()
        compare(shell.sidebar.unreadCount, 1)
        verify(shell.notificationsPanel.outageRow.visible)

        live.state = "current"
        compare(notices(), 0)
        compare(shell.notificationCenter.outage, null)
        verify(!shell.notificationsPanel.outageRow.visible)

        // A short interruption, and one the user cannot see, stay quiet.
        shell.liveOutage.noticeAfter = 60000
        live.state = "degraded"
        wait(100)
        live.state = "current"
        shell.liveOutage.noticeAfter = 100
        shell.visible = false
        live.state = "degraded"
        wait(600)
        compare(notices(), 0)
        compare(shell.notificationCenter.outage, null)
        shell.visible = true
        tryVerify(() => notices() === 1)
        live.state = "off"
        compare(notices(), 0)
    }

    function test_mark_all_read_covers_the_outage_entry() {
        const server = { pageSize: 50, rows: [] }
        const api = makeApi(shellRoutes(server))
        const shell = makeShell(api, makeLive(), makeClient(api))
        const center = shell.notificationCenter
        center.outage = { since: Date.now(), isRead: false }
        center.openPanel()
        verify(!shell.notificationsPanel.emptyLabel.visible)
        verify(shell.notificationsPanel.markAllButton.visible)
        shell.notificationsPanel.markAllButton.activate()
        compare(shell.sidebar.unreadCount, 0)
        compare(api.count("PATCH /api/notifications/read-all"), 0)
        verify(!shell.notificationsPanel.markAllButton.visible)
    }
}
