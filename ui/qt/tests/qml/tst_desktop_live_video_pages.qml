import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The movie, TV, people and search pages read again what changed on the server, without a loading state. */
TestCase {
    id: testCase
    name: "DesktopLiveVideoPages"
    when: windowShown
    width: 1280
    height: 800

    Component {
        id: liveComponent
        QtObject {
            property string state: "current"
            property bool ready: true
            property var families: ["catalog", "activity", "libraries"]
            signal changed(var families)
        }
    }

    Component {
        id: apiComponent
        QtObject {
            id: api
            /** The answer per path: the `data`, an answer object with `status`, or a function of the query. */
            property var routes: ({})
            property var requests: []
            /** While true, answers wait in `held` as the server gave them. */
            property bool hold: false
            property var held: []

            function send(method, path, body, query, callback) {
                api.requests.push({ method: method, path: path, body: body, query: query })
                const answer = testCase.answer(api.routes, method, path, body, query)
                if (api.hold) api.held.push(() => callback(answer))
                else callback(answer)
            }
            function release() {
                const answers = api.held
                api.held = []
                api.hold = false
                for (const answer of answers) answer()
            }
            function paths() { return api.requests.map(request => request.path) }
            function count(path) { return api.paths().filter(entry => entry === path).length }
            function get(path, callback) { api.send("GET", path, {}, {}, callback) }
            function getWithQuery(path, query, callback) { api.send("GET", path, {}, query, callback) }
            function post(path, body, callback) { api.send("POST", path, body, {}, callback) }
            function put(path, body, callback) { api.send("PUT", path, body, {}, callback) }
            function patch(path, body, callback) { api.send("PATCH", path, body, {}, callback) }
            function remove(path, body, callback) { api.send("DELETE", path, body, {}, callback) }
        }
    }

    Component {
        id: shellComponent
        Item {
            id: shell
            width: 1280
            height: 800
            property var api: null
            /** A page that has no names of the core for its reads follows this one. */
            property QtObject live: null
            property alias connects: scripted.connects
            readonly property alias client: scripted
            property alias router: routerItem
            property alias routeView: routeViewItem
            readonly property var page: routeViewItem.currentScreen
            property QtObject player: QtObject {
                property bool playerOpen: false
                function playViewingItem(item) {}
            }

            ScriptedClient {
                id: scripted
                server: shell.api
            }

            DesktopRouter { id: routerItem }

            DesktopRouteView {
                id: routeViewItem
                anchors.fill: parent
                router: routerItem
                controller: shell.player
                onScreenLoaded: screen => {
                    if (screen.client !== undefined) screen.client = shell.client
                    if (typeof screen.load === "function") screen.load()
                }
            }
        }
    }

    function answer(routes, method, path, body, query) {
        let route = routes[method + " " + path] !== undefined ? routes[method + " " + path] : routes[path]
        if (typeof route === "function") route = route(query, body)
        if (route === undefined) route = []
        if (route !== null && route.status !== undefined) return route
        const copy = JSON.parse(JSON.stringify(route))
        const paged = copy !== null && copy.meta !== undefined
        return { ok: true, status: 200, data: { data: paged ? copy.data : copy, meta: paged ? copy.meta : {} }, error: "" }
    }

    function refusal(status, error) { return { ok: false, status: status, data: null, error: error } }

    function list(count, make) { return Array.from({ length: count }, (unused, i) => make(i)) }

    function movie(i, extra) {
        return Object.assign({ publicId: "movie-" + i, title: "Movie " + i, year: 2020, watched: false,
                               videos: [{ publicId: "video-" + i, positionSeconds: 0 }] }, extra || {})
    }

    function group(i) { return { publicId: "group-" + i, collectionId: i, name: "Group " + i, count: 2 } }

    function person(i) { return { publicId: "person-" + i, name: "Person " + i, movieCount: 2 } }

    function series(i) { return { publicId: "series-" + i, name: "Series " + i, seasons: [], unseasonedCount: 1 } }

    function viewing(kind, i, extra) {
        return Object.assign({ titleKind: kind, titleId: kind + "-" + i, videoId: "video-" + i, title: "Title " + i,
                               seasonNumber: null, episodeNumber: null, positionSeconds: 60, expiresAt: null }, extra || {})
    }

    function episode(i, extra) {
        return Object.assign({ publicId: "episode-" + i, name: "Episode " + i, watched: false, seriesPublicId: "series-1",
                               seriesName: "Series 1", videos: [{ publicId: "video-" + i, positionSeconds: 0 }] }, extra || {})
    }

    function credit(i) {
        return { publicId: "credit-" + i, personPublicId: "person-" + i, name: "Person " + i, role: { job: "Actor" } }
    }

    /** Pages a list the way the server does, `limit` titles at a time. */
    function paged(rows) {
        return query => {
            const limit = Number(query.limit)
            const page = Number(query.page)
            return { data: rows().slice((page - 1) * limit, page * limit),
                     meta: { current_page: page, last_page: Math.max(1, Math.ceil(rows().length / limit)) } }
        }
    }

    function viewingRow(kind, rows, expiresAt) {
        return query => {
            if (query.kind !== undefined && query.kind !== kind) return { items: [], nextOffset: null, expiresAt: null }
            const next = Number(query.offset) + Number(query.limit)
            return { items: rows().slice(Number(query.offset), next), nextOffset: next < rows().length ? next : null,
                     expiresAt: expiresAt ? expiresAt() : null }
        }
    }

    /** A library with enough of everything for each page to scroll. */
    function library() {
        const movies = list(24, movie)
        const groups = list(24, group)
        const seasons = [{ publicId: "season-1", number: 1, name: "Season 1", ownedCount: 30, totalCount: 30 }]
        const credits = { data: list(30, credit), meta: { current_page: 1, last_page: 1 } }
        return {
            "/api/movies/": { data: movies, meta: { current_page: 1, last_page: 1 } },
            "/api/movies/discovery": { featured: null, recentlyAdded: movies.slice(0, 12), genres: [], franchises: groups.slice(0, 6) },
            "/api/movies/genres": list(50, i => ({ slug: "genre-" + i, name: "Genre " + i, count: 2 })),
            "/api/movies/collections": groups,
            "/api/movies/franchises": groups,
            "/api/movies/collections/group-1": { publicId: "group-1", name: "Group 1", revision: 1, count: 24, movies: movies },
            "/api/movies/franchises/1": { collectionId: 1, name: "Group 1", count: 24, movies: movies },
            "/api/movies/directors": list(50, person),
            "/api/movies/directors/person-1": person(1),
            "/api/movies/directors/person-1/movies": movies,
            "/api/movies/search/people": list(50, person),
            "/api/movies/search": { movies: movies, people: list(3, person), franchises: [], collections: [] },
            "/api/movies/movie-1": movie(1),
            "/api/movies/movie-1/credits": credits,
            "/api/user/movies/loved": movies,
            "/api/user/movies/recent": movies,
            "/api/user/movies/loved/state": { "movie-1": false },
            "/api/user/continue-watching": viewingRow("movie", () => []),
            "/api/user/up-next": viewingRow("episode", () => []),
            "/api/people": list(50, person),
            "/api/people/person-1": Object.assign(person(1), { movieCount: 24 }),
            "/api/people/person-1/credits": movies.map(entry => Object.assign({ kind: "movie", roles: [] }, entry)),
            "/api/tv/series": list(30, series),
            "/api/tv/series/series-1": Object.assign(series(1), { seasons: seasons, unseasonedCount: 0 }),
            "/api/tv/series/series-1/episodes": list(30, episode),
            "/api/tv/series/series-1/credits": credits,
            "/api/tv/episodes/episode-1": episode(1),
            "/api/tv/episodes/episode-1/credits": credits,
            "/api/tv/episodes/episode-1/videos/video-1/intro-segments": { segments: [] },
            "/api/libraries": [],
            "/api/albums/": list(3, i => ({ publicId: "album-" + i, title: "Album " + i })),
            "/api/artists/": list(3, i => ({ publicId: "artist-" + i, name: "Artist " + i })),
            "/api/songs/": list(3, i => ({ publicId: "song-" + i, title: "Song " + i }))
        }
    }

    function visit(item, use) {
        use(item)
        for (let i = 0; i < item.children.length; ++i) visit(item.children[i], use)
    }

    /** Opens a route in the shell's route view, with a live session or without, and forgets the page's first requests. */
    function open(route, routes, connects) {
        const api = createTemporaryObject(apiComponent, testCase)
        api.routes = Object.assign(library(), routes || {})
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            api: api, live: createTemporaryObject(liveComponent, testCase), connects: connects !== false
        })
        tryVerify(() => shell.page !== null)
        if (connects !== false) tryVerify(() => shell.client.current)
        shell.router.navigate(route)
        tryVerify(() => shell.page !== null && shell.page.route === route)
        visit(shell.page, item => { if (item.families !== undefined && item.live !== undefined) item.live = shell.live })
        settle(shell)
        api.requests = []
        return shell
    }

    /** Waits for the page and for the reads that follow another one's answer. */
    function settle(shell) {
        tryVerify(() => scrollArea(shell).settled)
        for (let count = -1; count !== shell.api.requests.length; wait(30)) count = shell.api.requests.length
    }

    /** The families that answer differently once the server has named this one. */
    function reached(family) { return family === "activity" ? ["activity"] : ["catalog", "activity", "libraries"] }

    function change(shell, families) {
        shell.live.changed(families.some(family => family !== "activity") ? reached("catalog") : families)
        shell.client.change(families)
    }

    function scrollArea(shell) {
        let found = null
        visit(shell.page, item => { if (found === null && item.settled !== undefined) found = item })
        return found
    }

    function card(shell, key) {
        let found = null
        visit(shell.page, item => { if (found === null && item.positionKey === key && item.visible) found = item })
        return found
    }

    /** The keys of the cards on show, in reading order. */
    function keys(shell, prefix) {
        const cards = []
        visit(shell.page, item => {
            if (item.positionKey === undefined || !item.visible || !String(item.positionKey).startsWith(prefix)) return
            const point = item.mapToItem(shell.page, 0, 0)
            cards.push({ key: String(item.positionKey), x: point.x, y: point.y })
        })
        return cards.sort((a, b) => a.y - b.y || a.x - b.x).map(entry => entry.key)
    }

    function test_each_page_reads_its_families_again_data() {
        const row = ["/api/user/continue-watching", "/api/user/up-next"]
        return [
            { route: "/movies", catalog: ["/api/movies/collections", "/api/movies/discovery"],
              activity: ["/api/user/movies/recent"].concat(row) },
            { route: "/movies/browse", catalog: ["/api/movies/", "/api/movies/genres"], activity: [] },
            { route: "/movies/genres", catalog: ["/api/movies/genres"], activity: [] },
            { route: "/movies/collections", catalog: ["/api/movies/collections", "/api/movies/franchises"], activity: [] },
            { route: "/movies/collections/group-1", catalog: ["/api/movies/collections/group-1"], activity: [] },
            { route: "/movies/franchises/1", catalog: ["/api/movies/franchises/1"], activity: [] },
            { route: "/movies/directors", catalog: ["/api/movies/directors"], activity: [] },
            { route: "/movies/directors/person-1", catalog: ["/api/movies/directors/person-1",
                                                             "/api/movies/directors/person-1/movies"], activity: [] },
            { route: "/movies/people", catalog: ["/api/movies/search/people"], activity: [] },
            { route: "/movies/favorites", catalog: [], activity: ["/api/user/movies/loved"] },
            { route: "/movies/recent", catalog: [], activity: ["/api/user/movies/recent"] },
            { route: "/movies/movie-1", catalog: ["/api/movies/movie-1", "/api/movies/movie-1/credits"],
              activity: ["/api/movies/movie-1", "/api/user/movies/loved/state"] },
            { route: "/people", catalog: ["/api/people"], activity: [] },
            { route: "/people/person-1", catalog: ["/api/people/person-1", "/api/people/person-1/credits"], activity: [] },
            { route: "/tv", catalog: ["/api/tv/series"], activity: row, libraries: ["/api/libraries"] },
            { route: "/tv/series/series-1", catalog: ["/api/tv/series/series-1", "/api/tv/series/series-1/credits",
                                                      "/api/tv/series/series-1/episodes"],
              activity: ["/api/tv/series/series-1/episodes"].concat(row) },
            { route: "/tv/episodes/episode-1", catalog: ["/api/tv/episodes/episode-1", "/api/tv/episodes/episode-1/credits",
                                                         "/api/tv/episodes/episode-1/videos/video-1/intro-segments"],
              activity: ["/api/tv/episodes/episode-1"] },
            { route: "/search?q=item&scope=all", catalog: ["/api/albums/", "/api/artists/", "/api/libraries", "/api/movies/search", "/api/songs/"],
              activity: [], libraries: ["/api/albums/", "/api/artists/", "/api/libraries", "/api/movies/search", "/api/songs/"] }
        ].map(entry => Object.assign({ tag: entry.route, libraries: [] }, entry))
    }

    function test_each_page_reads_its_families_again(row) {
        const shell = open(row.route)
        for (const family of ["catalog", "activity", "libraries"]) {
            shell.api.requests = []
            change(shell, [family])
            const expected = Array.from(new Set([].concat(...reached(family).map(name => row[name])))).sort()
            if (expected.length === 0) wait(150)
            else tryVerify(() => shell.api.requests.length >= expected.length, 1000, family + " is read again")
            compare(shell.api.paths().sort(), expected, family)
            // Reads in a burst are half a second apart.
            wait(600)
        }
    }

    function test_a_quiet_read_keeps_the_rows_that_did_not_change_data() {
        const recent = "/api/user/movies/recent"
        return [
            { route: "/movies", path: "/api/movies/discovery", family: "catalog", prefix: "recentlyAdded:movie-",
              rows: data => data.recentlyAdded },
            { route: "/movies", path: recent, family: "activity", prefix: "recentlyWatched:movie-" },
            { route: "/movies", path: "/api/movies/collections", family: "catalog", prefix: "collection:group-" },
            { route: "/movies/browse", path: "/api/movies/", family: "catalog", prefix: "movie-", rows: data => data.data },
            { route: "/movies/browse?view=list", path: "/api/movies/", family: "catalog", prefix: "movie-", rows: data => data.data },
            { route: "/movies/genres", path: "/api/movies/genres", family: "catalog", prefix: "genre-", id: "slug" },
            { route: "/movies/collections", path: "/api/movies/collections", family: "catalog", prefix: "collection:group-" },
            { route: "/movies/collections/group-1", path: "/api/movies/collections/group-1", family: "catalog",
              prefix: "movie-", rows: data => data.movies },
            { route: "/movies/franchises/1", path: "/api/movies/franchises/1", family: "catalog", prefix: "movie-",
              rows: data => data.movies },
            { route: "/movies/directors", path: "/api/movies/directors", family: "catalog", prefix: "person-" },
            { route: "/movies/directors/person-1", path: "/api/movies/directors/person-1/movies", family: "catalog", prefix: "movie-" },
            { route: "/movies/people", path: "/api/movies/search/people", family: "catalog", prefix: "person-" },
            { route: "/movies/favorites", path: "/api/user/movies/loved", family: "activity", prefix: "movie-" },
            { route: "/movies/recent", path: recent, family: "activity", prefix: "movie-" },
            { route: "/people", path: "/api/people", family: "catalog", prefix: "person-" },
            { route: "/people/person-1", path: "/api/people/person-1/credits", family: "catalog", prefix: "movie-" },
            { route: "/tv", path: "/api/tv/series", family: "catalog", prefix: "series-" },
            { route: "/tv/series/series-1", path: "/api/tv/series/series-1/episodes", family: "activity", prefix: "episode-" },
            { route: "/tv/episodes/episode-1", path: "/api/tv/episodes/episode-1/credits", family: "catalog", prefix: "credit-",
              rows: data => data.data },
            { route: "/search?q=item&scope=all", path: "/api/movies/search", family: "catalog", prefix: "movie:movie-",
              rows: data => data.movies }
        ].map(entry => Object.assign({ tag: entry.route + " " + entry.path, rows: data => data, id: "publicId" }, entry))
    }

    function test_a_quiet_read_keeps_the_rows_that_did_not_change(row) {
        const shell = open(row.route)
        const rows = row.rows(shell.api.routes[row.path])
        const first = row.prefix + String(rows[0][row.id]).split("-")[1]
        const view = scrollArea(shell).flickableItem
        const keep = keys(shell, row.prefix)[5]
        const shown = card(shell, keep)
        verify(shown !== null, "the page shows " + keep)
        tryVerify(() => view.contentHeight > view.height, 5000, "the page scrolls")
        view.contentY = Math.min(40, view.contentHeight - view.height)
        const y = view.contentY
        shown.forceActiveFocus()
        const before = keys(shell, row.prefix)

        // One title is gone, one is new at the start, one moved and one has another name.
        rows.shift()
        rows.push(rows.splice(1, 1)[0])
        const added = JSON.parse(JSON.stringify(rows[0]))
        added[row.id] = row.id === "slug" ? "genre-new" : row.prefix.split(":").pop() + "new"
        rows.unshift(added)
        rows[1][rows[1].title !== undefined ? "title" : "name"] = "Another name"
        shell.api.hold = true
        change(shell, [row.family])
        tryVerify(() => shell.api.count(row.path) === 1)
        verify(scrollArea(shell).ready, "a quiet read shows no loading state")
        compare(keys(shell, row.prefix), before)
        shell.api.release()

        tryVerify(() => card(shell, first) === null)
        verify(card(shell, keep) === shown, "the card of an unchanged title stays")
        verify(shown.activeFocus, "the card keeps the keyboard")
        // The home of the movies shows as many as fit side by side.
        const wanted = rows.slice(0, before.length).map(entry => row.prefix + String(entry[row.id]).split("-")[1])
        tryVerify(() => JSON.stringify(keys(shell, row.prefix)) === JSON.stringify(wanted), 1000, "the cards follow the order")
        compare(view.contentY, y)
    }

    function test_a_quiet_read_keeps_an_open_menu() {
        const shell = open("/movies/browse")
        const movies = shell.api.routes["/api/movies/"].data
        const shown = card(shell, "movie-2")
        shown.menu.openAt(shown, 20, 20)
        tryCompare(shown.menu.menu, "opened", true)
        verify(shown.menu.entries.some(entry => entry.id === "watched"))
        movies[2].watched = true
        movies.push(movie(90))
        change(shell, ["catalog"])
        tryVerify(() => card(shell, "movie-90") !== null)
        verify(shown.menu.menu.opened, "the menu stays open")
        verify(shown.menu.entries.some(entry => entry.id === "unwatched"), "the menu shows the new state")
    }

    function test_a_failed_quiet_read_keeps_the_page_and_is_repeated() {
        const shell = open("/movies/favorites")
        const movies = shell.api.routes["/api/user/movies/loved"]
        shell.api.routes["/api/user/movies/loved"] = refusal(503, "The server is busy.")
        change(shell, ["activity"])
        tryVerify(() => shell.api.requests.length === 1)
        compare(shell.page.movies.length, 24)
        compare(shell.page.errorMessage, "")
        shell.api.routes["/api/user/movies/loved"] = movies.slice(0, 5)
        tryVerify(() => shell.page.movies.length === 5, 3000)

        shell.api.routes["/api/user/movies/loved"] = refusal(403, "Not allowed.")
        change(shell, ["activity"])
        tryCompare(shell.page, "errorMessage", "Not allowed.")
        compare(shell.page.movies.length, 0)
    }

    function test_a_removed_title_shows_the_page_as_not_found_data() {
        return [
            { tag: "movie", route: "/movies/movie-1", path: "/api/movies/movie-1", title: "Movie unavailable" },
            { tag: "collection", route: "/movies/collections/group-1", path: "/api/movies/collections/group-1",
              title: "Collection not found" },
            { tag: "franchise", route: "/movies/franchises/1", path: "/api/movies/franchises/1", title: "Franchise not found" },
            { tag: "director", route: "/movies/directors/person-1", path: "/api/movies/directors/person-1",
              title: "Director not found" },
            { tag: "person", route: "/people/person-1", path: "/api/people/person-1", title: "Person not found" },
            { tag: "series", route: "/tv/series/series-1", path: "/api/tv/series/series-1", title: "Series unavailable" },
            { tag: "episode", route: "/tv/episodes/episode-1", path: "/api/tv/episodes/episode-1", title: "Episode unavailable" }
        ]
    }

    function test_a_removed_title_shows_the_page_as_not_found(row) {
        const shell = open(row.route)
        verify(!shell.page.notFound)
        const title = shell.api.routes[row.path]
        for (const path in shell.api.routes) {
            if (path.startsWith(row.path)) shell.api.routes[path] = refusal(404, "Not found.")
        }
        change(shell, ["catalog"])
        tryCompare(shell.page, "notFound", true)
        verify(shell.page.stateView.emptyState.visible)
        compare(shell.page.stateView.emptyState.title, row.title)
        compare(keys(shell, ""), [])

        shell.api.routes = Object.assign(library(), { [row.path]: title })
        change(shell, ["catalog"])
        tryCompare(shell.page, "notFound", false)
        verify(!shell.page.stateView.active)
    }

    function test_a_page_past_the_end_goes_to_the_last_one() {
        let count = 60
        const shell = open("/movies/favorites?page=3", { "/api/user/movies/loved": paged(() => list(count, movie)) })
        compare(shell.page.movies.length, 12)
        count = 30
        change(shell, ["activity"])
        tryVerify(() => shell.page.movies.length === 6)
        compare(shell.page.currentPage, 2)
        compare(shell.page.totalPages, 2)
    }

    function test_unapplied_filters_stay_out_of_a_quiet_read() {
        const shell = open("/movies/browse?genre=genre-2")
        shell.page.genreCombo.optionSelected("genre-4")
        shell.page.watchedCombo.optionSelected("watched")
        shell.page.searchField.text = "half typed"
        change(shell, ["catalog"])
        tryVerify(() => shell.api.count("/api/movies/") === 1)
        const query = shell.api.requests.find(request => request.path === "/api/movies/").query
        compare(query.genre, "genre-2")
        compare(query.q, undefined)
        compare(query.watched, "all")
        compare(shell.page.genreCombo.value, "genre-4")
        compare(shell.page.watchedCombo.value, "watched")
        compare(shell.page.searchField.text, "half typed")
    }

    function test_a_renamed_collection_keeps_the_name_that_is_being_typed() {
        const shell = open("/movies/collections/group-1")
        const collection = shell.api.routes["/api/movies/collections/group-1"]
        collection.name = "Renamed elsewhere"
        change(shell, ["catalog"])
        tryCompare(shell.page.nameField, "text", "Renamed elsewhere")
        shell.page.nameField.text = "Half typed"
        collection.name = "Renamed again"
        change(shell, ["catalog"])
        tryCompare(shell.page, "displayTitle", "Renamed again")
        compare(shell.page.nameField.text, "Half typed")
    }

    function test_a_failed_read_of_the_favorite_state_is_repeated() {
        const shell = open("/movies/movie-1", { "/api/user/movies/loved/state": { "movie-1": true } })
        const entry = () => shell.page.menu.entries.find(item => ["favorite", "unfavorite"].includes(item.id))
        tryVerify(() => entry().label === "Remove from Favorites")
        shell.api.routes["/api/user/movies/loved/state"] = refusal(503, "The server is busy.")
        change(shell, ["activity"])
        tryVerify(() => shell.api.count("/api/user/movies/loved/state") === 1)
        compare(entry().label, "Remove from Favorites")
        verify(entry().enabled)
        shell.api.routes["/api/user/movies/loved/state"] = { "movie-1": false }
        tryVerify(() => entry().label === "Add to Favorites", 3000)
        compare(shell.api.count("/api/user/movies/loved/state"), 2)
    }

    function test_a_read_from_before_a_change_does_not_undo_it_data() {
        return [
            { tag: "collection order", route: "/movies/collections/group-1", path: "/api/movies/collections/group-1",
              change: page => page.moveMovie(1, -1), shown: page => page.movies[0].publicId, wanted: "movie-1" },
            { tag: "watched movie", route: "/movies/movie-1", path: "/api/movies/movie-1",
              change: page => page.menu.trigger("watched"), shown: page => page.isWatched, wanted: true },
            { tag: "favorite movie", route: "/movies/movie-1", path: "/api/user/movies/loved/state",
              change: page => page.toggleFavorite(), shown: page => page.favorite, wanted: true }
        ]
    }

    function test_a_read_from_before_a_change_does_not_undo_it(row) {
        const shell = open(row.route)
        const routes = shell.api.routes
        routes["PUT /api/movies/collections/group-1/order"] = (query, body) => {
            const collection = routes["/api/movies/collections/group-1"]
            collection.movies = body.movieIds.map(id => collection.movies.find(entry => entry.publicId === id))
            collection.revision += 1
            return collection
        }
        routes["PUT /api/activity/watched/movie/movie-1"] = (query, body) => {
            routes["/api/movies/movie-1"].watched = body.watched
            return { watched: body.watched }
        }
        routes["PUT /api/user/movies/loved/movie-1"] = () => {
            routes["/api/user/movies/loved/state"] = { "movie-1": true }
            return { favorited: true }
        }
        shell.api.hold = true
        change(shell, ["catalog", "activity"])
        tryVerify(() => shell.api.count(row.path) === 1)
        const early = shell.api.held
        shell.api.held = []
        shell.api.hold = false
        row.change(shell.page)
        tryVerify(() => row.shown(shell.page) === row.wanted)
        for (const answer of early) answer()
        compare(row.shown(shell.page), row.wanted)
        tryVerify(() => shell.api.count(row.path) >= 2, 3000, "the dropped read is repeated")
        compare(row.shown(shell.page), row.wanted)
    }

    function test_the_viewing_row_keeps_the_titles_shown_more() {
        let rows = list(50, i => viewing("movie", i))
        const shell = open("/movies", { "/api/user/continue-watching": viewingRow("movie", () => rows) })
        const row = shell.page.continueRow
        row.showMoreButton.activate()
        tryVerify(() => row.items.length === 40)
        shell.api.requests = []
        const shown = card(shell, "Continue Watching:movie-30")
        rows = rows.slice(1)
        shell.api.hold = true
        change(shell, ["activity"])
        tryVerify(() => shell.api.count("/api/user/continue-watching") === 1)
        verify(!row.loading)
        verify(row.showMoreButton.enabled)
        shell.api.release()
        tryVerify(() => row.items[39].titleId === "movie-40")
        compare(row.items.length, 40)
        verify(card(shell, "Continue Watching:movie-30") === shown)
    }

    function test_an_empty_up_next_row_appears_once_there_is_an_episode() {
        let rows = []
        const shell = open("/movies", { "/api/user/up-next": viewingRow("episode", () => rows) })
        verify(!shell.page.upNextRow.visible)
        rows = [viewing("episode", 1)]
        change(shell, ["activity"])
        tryCompare(shell.page.upNextRow, "visible", true)
        rows = []
        change(shell, ["activity"])
        tryCompare(shell.page.upNextRow, "visible", false)
    }

    function test_closing_the_player_reads_the_row_once_data() {
        return [{ tag: "with a live session", ready: true }, { tag: "without one", ready: false }]
    }

    function test_closing_the_player_reads_the_row_once(row) {
        const shell = open("/movies", {}, row.ready)
        shell.player.playerOpen = true
        shell.player.playerOpen = false
        // The server announces the position once it has saved it, a moment after the player closed.
        if (row.ready) change(shell, ["activity"])
        tryVerify(() => shell.api.count("/api/user/continue-watching") > 0)
        wait(1000)
        compare(shell.api.count("/api/user/continue-watching"), 1)
    }

    function test_the_row_is_read_again_when_its_first_title_expires() {
        let expiry = new Date(Date.now() + 1500).toISOString()
        let rows = [viewing("movie", 1, { expiresAt: expiry }), viewing("movie", 2)]
        // Without a live session the expiry is the only reason to read.
        const shell = open("/movies", { "/api/user/continue-watching": viewingRow("movie", () => rows, () => expiry) }, false)
        wait(300)
        compare(shell.api.count("/api/user/continue-watching"), 0)
        rows = [viewing("movie", 2)]
        expiry = null
        tryVerify(() => shell.page.continueRow.items.length === 1, 3000)
        compare(shell.page.continueRow.items[0].titleId, "movie-2")
        wait(300)
        compare(shell.api.count("/api/user/continue-watching"), 1)
    }

    function test_an_expired_title_the_server_still_lists_is_not_read_in_a_loop() {
        const expiry = new Date(Date.now() - 5000).toISOString()
        const shell = open("/movies", {
            "/api/user/continue-watching": viewingRow("movie", () => [viewing("movie", 1, { expiresAt: expiry })], () => expiry)
        }, false)
        shell.api.requests = []
        wait(900)
        verify(shell.api.count("/api/user/continue-watching") <= 1)
    }

    function test_the_intro_is_read_once_the_episode_names_its_video() {
        const intro = "/api/tv/episodes/episode-1/videos/video-1/intro-segments"
        const api = createTemporaryObject(apiComponent, testCase)
        api.routes = Object.assign(library(), { [intro]: { segments: [{ startSeconds: 5, endSeconds: 40 }] } })
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, { api: api })
        tryVerify(() => shell.page !== null && shell.client.current)
        api.hold = true
        shell.router.navigate("/tv/episodes/episode-1")
        tryVerify(() => api.count("/api/tv/episodes/episode-1") > 0)
        compare(api.count(intro), 0)
        api.release()
        tryVerify(() => shell.page.introSegments.length === 1)
        compare(api.count(intro), 1)
    }

    function test_a_series_follows_its_seasons() {
        const shell = open("/tv/series/series-1")
        const shown = shell.api.routes["/api/tv/series/series-1"]
        shown.seasons.push({ publicId: "season-2", number: 2, name: "Season 2", ownedCount: 0, totalCount: 5 })
        change(shell, ["catalog"])
        tryVerify(() => shell.page.seasonTabs.length === 2)
        compare(shell.page.selectedSeasonId, "season-1")
        shell.page.selectSeason("season-2")
        tryVerify(() => shell.page.selectedSeasonId === "season-2")
        tryCompare(shell.page.episodes, "length", 0)
        settle(shell)

        shown.seasons[1].ownedCount = 1
        shell.api.requests = []
        change(shell, ["catalog"])
        tryVerify(() => shell.page.episodes.length === 30, 1000, "the first episode of a season lists it")
        compare(shell.api.requests.find(request => request.path.endsWith("/episodes")).query.season, "season-2")

        shown.seasons.pop()
        change(shell, ["catalog"])
        tryCompare(shell.page, "selectedSeasonId", "season-1")
        compare(shell.page.seasonTabsControl.currentKey, "season-1")
        tryVerify(() => shell.api.requests.filter(request => request.path.endsWith("/episodes")).pop().query.season === "season-1")
    }

    function test_a_season_that_did_not_change_keeps_its_tab() {
        const shell = open("/tv/series/series-1")
        const tab = shell.page.seasonTabsControl.itemAt(0)
        tab.forceActiveFocus()
        shell.api.routes["/api/tv/series/series-1"].overview = "A new overview."
        change(shell, ["catalog"])
        tryVerify(() => shell.page.series.overview === "A new overview.")
        verify(shell.page.seasonTabsControl.itemAt(0) === tab)
        verify(tab.activeFocus)
    }
}
