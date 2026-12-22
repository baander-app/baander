import QtQuick
import QtTest
import Baander.Desktop.Components

TestCase {
    id: testCase
    name: "DesktopLiveReload"
    when: windowShown
    width: 400
    height: 300

    readonly property Item host: testCase.Window.window ? testCase.Window.window.contentItem : null

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: ["playlists", "activity"]
            signal changed(var families)
            function isFamily(name) { return ["playlists", "activity", "sessions"].indexOf(name) >= 0 }
        }
    }

    Component {
        id: pageComponent
        Item {
            id: page
            property var live: null
            property bool held: false
            property int sampleInterval: 0
            property var pending: []
            property bool answers: true
            property int reads: 0
            readonly property alias helper: helper
            anchors.fill: parent

            function answer(ok) {
                const next = page.pending.slice()
                const done = next.shift()
                page.pending = next
                done(ok)
            }

            DesktopLiveReload {
                id: helper
                live: page.live
                families: ["playlists"]
                held: page.held
                sampleInterval: page.sampleInterval
                reload: function(done) {
                    page.reads += 1
                    if (page.answers) done(true)
                    else page.pending = page.pending.concat([done])
                }
            }
        }
    }

    function makePage(properties) {
        const live = createTemporaryObject(liveComponent, testCase)
        const page = createTemporaryObject(pageComponent, testCase.host, Object.assign({ live: live }, properties || {}))
        verify(page !== null)
        tryCompare(page.helper, "shown", true)
        return page
    }

    function test_a_visible_page_reads_once_for_a_burst_of_its_families() {
        const page = makePage()
        page.live.changed(["activity"])
        wait(200)
        compare(page.reads, 0)
        for (let i = 0; i < 5; ++i) page.live.changed(["activity", "playlists"])
        compare(page.reads, 0)
        tryCompare(page, "reads", 1)
        wait(700)
        compare(page.reads, 1)
        verify(!page.helper.stale)
    }

    function test_a_running_burst_is_spaced_but_never_starved() {
        const page = makePage()
        const started = Date.now()
        while (page.reads < 3) {
            verify(Date.now() - started < 10000, "reads: " + page.reads)
            page.live.changed(["playlists"])
            wait(40)
        }
        verify(Date.now() - started >= 1000)
    }

    function test_a_hidden_page_goes_stale_and_reads_when_shown() {
        const page = makePage()
        page.visible = false
        page.live.changed(["playlists"])
        page.live.changed(["playlists"])
        wait(250)
        compare(page.reads, 0)
        verify(page.helper.stale)
        page.visible = true
        tryCompare(page, "reads", 1)
        verify(!page.helper.stale)
        page.visible = false
        page.visible = true
        wait(700)
        compare(page.reads, 1)
    }

    function test_a_change_during_a_read_causes_another() {
        const page = makePage({ answers: false })
        page.live.changed(["playlists"])
        tryCompare(page, "reads", 1)
        page.live.changed(["playlists"])
        wait(700)
        compare(page.reads, 1)
        page.answer(true)
        tryCompare(page, "reads", 2)
        page.answer(true)
        wait(700)
        compare(page.reads, 2)
    }

    function test_a_failed_read_is_repeated_later() {
        const page = makePage({ answers: false })
        page.live.changed(["playlists"])
        tryCompare(page, "reads", 1)
        page.answer(false)
        const failed = Date.now()
        verify(page.helper.stale)
        tryCompare(page, "reads", 2)
        verify(Date.now() - failed >= 950, "a failed read must wait longer than an ordinary one")
        page.answer(true)
        verify(!page.helper.stale)
    }

    function test_a_held_page_does_not_read_and_reports_a_newer_version() {
        const page = makePage({ held: true })
        verify(!page.helper.newerAvailable)
        page.live.changed(["playlists"])
        verify(page.helper.newerAvailable)
        wait(250)
        compare(page.reads, 0)
        page.held = false
        tryCompare(page, "reads", 1)
        verify(!page.helper.newerAvailable)
    }

    function test_nothing_is_read_before_the_session_is_ready() {
        const page = makePage()
        page.live.ready = false
        page.live.changed(["playlists"])
        wait(250)
        compare(page.reads, 0)
        page.live.ready = true
        tryCompare(page, "reads", 1)
    }

    function test_sampling_runs_only_while_shown_and_permitted() {
        const page = makePage({ sampleInterval: 200 })
        tryVerify(() => page.reads >= 2, 3000)
        page.visible = false
        const before = page.reads
        wait(500)
        compare(page.reads, before)
        page.visible = true
        tryVerify(() => page.reads > before)
        page.live.families = ["activity"]
        wait(700)
        const refused = page.reads
        wait(700)
        compare(page.reads, refused)
    }

    function test_a_page_without_a_live_session_stays_idle() {
        const page = createTemporaryObject(pageComponent, testCase.host, { sampleInterval: 100 })
        wait(300)
        compare(page.reads, 0)
        verify(!page.helper.stale)
    }

    Component {
        id: misspelledComponent
        DesktopLiveReload { families: ["playlist"] }
    }

    function test_an_unknown_family_is_reported() {
        const live = createTemporaryObject(liveComponent, testCase)
        ignoreWarning("Unknown live data family: playlist")
        createTemporaryObject(misspelledComponent, testCase, { live: live })
    }
}
