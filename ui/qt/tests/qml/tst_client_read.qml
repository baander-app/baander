import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Test

TestCase {
    id: testCase
    name: "ClientRead"
    when: windowShown
    width: 400
    height: 300

    FakeServer {
        id: fake
        property var titles: ["Gold", "Silver", "Bronze"]
        routes: ({
            "/api/albums/": query => fake.page(
                fake.titles.slice((query.page - 1) * query.limit, query.page * query.limit).map(title => ({ publicId: title, title: title })),
                { last_page: Math.max(1, Math.ceil(fake.titles.length / query.limit)), total: fake.titles.length })
        })
    }

    Component {
        id: clientComponent
        ScriptedClient { server: fake }
    }

    Component {
        id: pageComponent
        Item {
            id: page
            property var client: null
            property alias read: read
            property alias actions: actions
            property int rowChanges: 0
            property int answers: 0
            anchors.fill: parent
            ClientRead {
                id: read
                client: page.client
                name: "library.albums"
                parameters: ({ limit: 2 })
                onRowsChanged: ++page.rowChanges
                onChanged: ++page.answers
            }
            ClientActions { id: actions; client: page.client }
        }
    }

    property var client: null
    property var page: null

    function init() {
        fake.titles = ["Gold", "Silver", "Bronze"]
        fake.requests = []
        fake.hold = false
        fake.held = []
        testCase.client = createTemporaryObject(clientComponent, testCase)
        tryCompare(testCase.client, "current", true)
        // A TestCase is not visible, and neither is what it holds.
        testCase.page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, { client: testCase.client })
    }

    function titles() { return testCase.page.read.rows.map(row => row.title).join(" ") }
    function reads() { return fake.reads("/api/albums/") }
    /** Waits until the page shows the answer to its read number `count`. */
    function settle(count) {
        tryVerify(() => testCase.reads() === count && !testCase.page.read.loading, 5000)
    }

    function test_an_answer_makes_only_the_rows_anew_that_it_changes() {
        fake.titles = ["Gold", "Silver", "Bronze", "Tin", "Iron"]
        testCase.page.read.parameters = { limit: 5 }
        tryVerify(() => titles() === "Gold Silver Bronze Tin Iron")
        const before = testCase.page.read.rows
        fake.titles = ["Gold", "Silver", "Copper", "Lead", "Tin", "Iron"]
        testCase.page.read.parameters = { limit: 6 }
        tryVerify(() => titles() === "Gold Silver Copper Lead Tin Iron")
        const now = testCase.page.read.rows
        compare([now[0] === before[0], now[1] === before[1], now[4] === before[3], now[5] === before[4]], [true, true, true, true])
        compare(before.length, 5)
    }

    function test_readsOnceAndGrows() {
        const read = testCase.page.read
        verify(read.loading)
        verify(!read.empty)
        compare(read.rows.length, 0)
        testCase.settle(1)
        compare(testCase.titles(), "Gold Silver")
        compare(read.total, 3)
        compare(read.pages, 2)
        verify(!read.complete)
        read.more()
        verify(read.loadingMore)
        tryCompare(read, "complete", true)
        compare(testCase.titles(), "Gold Silver Bronze")
        compare(testCase.page.rowChanges, 2)
        compare(testCase.page.answers, 2)
    }

    function test_otherParametersKeepTheRowsUntilTheirAnswer() {
        const read = testCase.page.read
        testCase.settle(1)
        fake.hold = true
        read.parameters = { limit: 2, sort: "year" }
        read.page = 2
        verify(read.loading)
        tryCompare(fake.held, "length", 1)
        compare(testCase.titles(), "Gold Silver")
        compare(fake.requests[1].query, { limit: 2, page: 2, sort: "year" })
        fake.release()
        tryCompare(read, "loading", false)
        compare(testCase.titles(), "Bronze")
        compare(testCase.reads(), 2)
        read.parameters = { limit: 2, sort: "year" }
        wait(50)
        compare(testCase.reads(), 2)
    }

    function test_aLateReportOfTheParametersBeforeIsNoAnswer() {
        const read = testCase.page.read
        testCase.settle(1)
        read.held = true
        testCase.client.change(["catalog"])
        tryCompare(read, "newerHeld", true)
        let late = 0
        read.loadingChanged.connect(() => { if (!read.loading && testCase.titles() !== "Gold") ++late })
        // Both in one turn of the core's loop, which then tells the watch from before that nothing is held.
        testCase.page.actions.call("library.albums", { limit: 3 }, () => {
            read.held = false
            read.parameters = { limit: 1 }
        })
        testCase.settle(3)
        compare(testCase.titles(), "Gold")
        compare(late, 0)
    }

    function test_aChangeIsReadWhileThePageIsShown() {
        const read = testCase.page.read
        testCase.settle(1)
        fake.titles = ["Platinum"]
        testCase.page.visible = false
        testCase.client.change(["catalog"])
        wait(700)
        compare(testCase.reads(), 1)
        testCase.page.visible = true
        tryVerify(() => testCase.titles() === "Platinum", 5000)
        compare(testCase.reads(), 2)
        verify(!read.loading)

        read.held = true
        fake.titles = ["Platinum", "Tin"]
        testCase.client.change(["catalog"])
        tryCompare(read, "newerHeld", true)
        compare(testCase.titles(), "Platinum")
        read.held = false
        tryVerify(() => testCase.titles() === "Platinum Tin", 5000)
        verify(!read.newerHeld)
    }

    function test_theLastRowOfAPageTakesThePageWithIt() {
        const read = testCase.page.read
        read.page = 2
        testCase.settle(1)
        compare(testCase.titles(), "Bronze")
        fake.titles = ["Gold", "Silver"]
        read.refresh()
        tryCompare(read, "page", 1)
        compare(testCase.titles(), "Gold Silver")
        const count = testCase.reads()
        wait(100)
        verify(testCase.reads() <= count + 1)
    }

    function test_failures_data() {
        return [
            { tag: "hidden", status: 404, error: "This album is gone.", notFound: true, denied: false },
            { tag: "denied", status: 403, error: "You may not see this.", notFound: false, denied: true },
            { tag: "refused", status: 422, error: "Unknown order.", notFound: false, denied: false }
        ]
    }
    function test_failures(data) {
        const read = testCase.page.read
        testCase.settle(1)
        const albums = fake.routes["/api/albums/"]
        fake.routes["/api/albums/"] = () => fake.refusal(data.status, data.error)
        read.retry()
        tryCompare(read, "errorMessage", data.error)
        compare(read.notFound, data.notFound)
        compare(read.denied, data.denied)
        compare(read.rows.length, 0)
        verify(!read.empty)
        fake.routes["/api/albums/"] = albums
        read.retry()
        compare(read.errorMessage, "")
        tryCompare(read, "loading", false)
        compare(testCase.titles(), "Gold Silver")
    }

    function test_aRefreshTellsWhatItDoes() {
        const read = testCase.page.read
        testCase.settle(1)
        const albums = fake.routes["/api/albums/"]
        fake.routes["/api/albums/"] = () => fake.refusal(503, "The server is busy.")
        fake.hold = true
        read.refresh()
        verify(read.refreshing)
        verify(!read.loading)
        tryCompare(fake.held, "length", 1)
        fake.release()
        tryCompare(read, "refreshing", false)
        compare(read.refreshError, "The server is busy.")
        compare(read.errorMessage, "")
        compare(testCase.titles(), "Gold Silver")
        fake.routes["/api/albums/"] = albums
        read.refresh()
        tryCompare(read, "refreshing", false)
        compare(read.refreshError, "")
    }

    function test_otherParametersAndARetryAreOneRead() {
        const read = testCase.page.read
        testCase.settle(1)
        read.parameters = { limit: 1 }
        read.retry()
        testCase.settle(2)
        wait(100)
        compare(testCase.reads(), 2)
        compare(testCase.titles(), "Gold")
    }

    function test_nothingIsReadWithoutANameOrWhileInactive() {
        const read = testCase.page.read
        testCase.settle(1)
        read.active = false
        verify(!read.loading)
        compare(read.rows.length, 0)
        compare(read.value, null)
        testCase.client.change(["catalog"])
        wait(300)
        compare(testCase.reads(), 1)
        read.active = true
        testCase.settle(2)
        compare(testCase.titles(), "Gold Silver")
    }

    function test_actionsAnswerOnce() {
        const actions = testCase.page.actions
        const answers = []
        actions.call("library.albums", { limit: 1 }, answer => answers.push(answer))
        verify(actions.busy)
        tryCompare(answers, "length", 1)
        verify(answers[0].ok)
        compare(answers[0].value.rows.length, 1)
        verify(!actions.busy)
        actions.call("library.nothing", {}, answer => answers.push(answer))
        tryCompare(answers, "length", 2)
        verify(!answers[1].ok)
        compare(answers[1].code, "unknown_name")
        actions.call("library.albums")
        actions.upload("library.albums", {}, "file:///nowhere/cover.png", answer => answers.push(answer))
        compare(answers[2].code, "file_unreadable")
    }

    function test_aPageThatHasGoneHearsNothing() {
        testCase.settle(1)
        const answers = []
        fake.hold = true
        testCase.page.actions.call("library.albums", {}, answer => answers.push(answer))
        tryCompare(fake.held, "length", 1)
        testCase.page.destroy()
        wait(0)
        fake.release()
        wait(50)
        compare(answers.length, 0)
    }

    function test_aPageOutlivesItsClient() {
        testCase.settle(1)
        const answers = []
        fake.hold = true
        testCase.page.actions.call("library.albums", {}, answer => answers.push(answer))
        testCase.page.read.refresh()
        testCase.client.destroy()
        wait(0)
        compare(testCase.page.read.client, null)
        compare(testCase.page.read.rows.length, 0)
        verify(!testCase.page.actions.busy)
        fake.release()
        wait(50)
        compare(answers.length, 0)
        testCase.page.read.refresh()
    }
}
