import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell

/** The titles that wait for a match are read again after a change on the server. */
TestCase {
    id: testCase
    name: "DesktopAdminLive"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: library; AdminLibraryPage {} }

    function test_a_read_follows_its_family_data() {
        return [
            { tag: "titles", path: "/api/admin/video-matches/reviews", family: "admin-metadata" },
            { tag: "libraries", path: "/api/libraries", family: "libraries" }
        ]
    }

    function test_a_read_follows_its_family(row) {
        const route = "/admin/library?tab=metadata"
        const server = createTemporaryObject(serverComponent, testCase)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const page = createTemporaryObject(library, testCase.Window.window.contentItem,
                                           { api: server, auth: server.superAdmin, router: router })
        server.watch(page)
        tryVerify(() => server.reads(row.path) === 1)
        server.live.changed(["playlists"])
        wait(250)
        compare(server.reads(row.path), 1)
        server.live.changed([row.family])
        tryVerify(() => server.reads(row.path) === 2)
    }
}
