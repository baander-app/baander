import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of a numbered list of cards fill the window. */
TestCase {
    id: testCase
    name: "DesktopPageFill"
    when: windowShown
    width: 1280
    height: 800

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: movies; MoviesFavoritesPage { anchors.fill: undefined } }

    readonly property var library: Array.from({ length: 300 }, (_, index) => ({ publicId: "m" + index, title: "Film " + index }))

    /** `prepare` gets the server and returns what to do with the page before its first answer. */
    function open(width, height, router, prepare) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = {
            "/api/user/movies/loved": query => {
                const from = (query.page - 1) * query.limit
                return server.page(testCase.library.slice(from, from + query.limit),
                                   { current_page: query.page, last_page: Math.ceil(300 / query.limit), total: 300 })
            }
        }
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const meanwhile = prepare ? prepare(server) : null
        const page = createTemporaryObject(movies, testCase.Window.window.contentItem,
                                           { client: client, router: router, width: width, height: height })
        if (meanwhile) meanwhile(page)
        tryVerify(() => !page.loading && page.movies.length > 0)
        return page
    }

    function titles(page) { return page.movies.map(movie => movie.title) }

    function test_a_page_has_whole_rows_that_fill_the_window_data() {
        return [
            { tag: "smallest window", width: 744, height: 356, count: 24 },
            { tag: "usual window", width: 856, height: 776, count: 24 },
            { tag: "2560 x 1440", width: 1976, height: 1316, count: 50 },
            { tag: "3840 x 2160", width: 3256, height: 2036, count: 85 }
        ]
    }

    function test_a_page_has_whole_rows_that_fill_the_window(row) {
        const router = createTemporaryObject(routerComponent, testCase, { route: "/movies/favorites", entries: ["/movies/favorites"] })
        const page = open(row.width, row.height, router)
        compare(page.movies.length, row.count)
        const cards = Array.from({ length: page.gridRepeater.count }, (_, index) => page.gridRepeater.itemAt(index))
        const columns = cards.filter(card => card.y === cards[0].y).length
        compare(row.count % columns, 0)
    }

    function test_a_window_that_grows_stays_at_the_same_films() {
        const route = "/movies/favorites?page=3"
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = open(856, 776, router)
        compare(titles(page)[0], "Film 48")
        page.width = 1976
        page.height = 1316
        tryVerify(() => page.movies.length === 50)
        verify(titles(page).indexOf("Film 48") >= 0)
        compare(router.route, "/movies/favorites")
        compare(page.previousButton.enabled, false)

        // A smaller window keeps the page.
        page.width = 856
        page.height = 776
        wait(400)
        compare(page.movies.length, 50)
    }

    function test_back_leads_to_the_same_films_in_a_window_of_another_size() {
        const route = "/movies/favorites?page=3"
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const before = open(856, 776, router)
        const first = titles(before)[0]
        // As often as one likes, also when the size has changed in between.
        let page = before
        for (const [width, height] of [[1976, 1316], [1976, 1316], [856, 776], [1976, 1316]]) {
            router.navigate("/movies/m48")
            page.destroy()
            wait(0)
            router.back()
            page = open(width, height, router)
            verify(titles(page).indexOf(first) >= 0, width + ": " + titles(page)[0])
        }
        page.destroy()
    }

    function test_a_window_that_grows_back_finds_the_page_that_its_route_names() {
        const route = "/movies/favorites?page=4"
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const wide = open(1656, 940, router)
        const count = wide.movies.length
        const first = titles(wide)[0]
        verify(count > 24)
        router.navigate("/movies/m96")
        wide.destroy()
        wait(0)
        router.back()
        const page = open(856, 776, router)
        compare(page.movies.length, 24)
        verify(titles(page).indexOf(first) >= 0)
        const shown = titles(page)[0]
        page.width = 1656
        page.height = 940
        tryVerify(() => page.movies.length === count)
        verify(titles(page).indexOf(shown) >= 0, titles(page)[0])
    }

    function test_a_window_that_grows_during_the_first_read_is_filled_too() {
        const router = createTemporaryObject(routerComponent, testCase, { route: "/movies/favorites", entries: ["/movies/favorites"] })
        const page = open(856, 776, router, server => {
            server.hold = true
            return page => {
                page.width = 1976
                page.height = 1316
                wait(400)
                server.release()
            }
        })
        tryVerify(() => page.movies.length === 50)
    }
}
