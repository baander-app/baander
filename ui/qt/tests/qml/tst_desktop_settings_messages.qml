import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopSettingsMessages"
    when: windowShown
    width: 1440
    height: 900

    readonly property string path: "/api/notifications/preferences/"
    /** The pages of the shell take it from their context. */
    property var desktopClient: null

    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: sectionComponent; SettingsMessagesSection { width: 640 } }
    Component { id: shellComponent; DesktopShell { anchors.fill: parent } }

    ScreenReader { id: reader }

    function cleanup() { DesktopTheme.textScale = 1 }

    /** What the server stores. The sign-in of a new device always appears in the app. */
    function storedChoices() {
        const choice = (category, channel, enabled, isOffered) => ({ category: category, channel: channel, enabled: enabled, updatedAt: null, isOffered: isOffered !== false })
        return [
            choice("security", "in_app", true, false), choice("security", "email", true), choice("security", "push", false),
            choice("background_jobs", "in_app", true), choice("background_jobs", "email", false), choice("background_jobs", "push", false),
            choice("media_changes", "in_app", true, false),
            choice("party", "in_app", true), choice("party", "email", false), choice("party", "push", true),
            choice("podcasts", "in_app", true), choice("podcasts", "email", false), choice("podcasts", "push", true), choice("podcasts", "webhook", false, false)
        ]
    }

    /** A server that keeps what it is sent, and its client. */
    function connect(routes) {
        const stored = testCase.storedChoices()
        const server = createTemporaryObject(serverComponent, testCase, { routes: Object.assign({
            [testCase.path]: () => stored,
            ["PUT " + testCase.path]: (query, body) => {
                for (const change of body.preferences) stored.find(choice => choice.category === change.category && choice.channel === change.channel).enabled = change.enabled
                return { updated: true }
            }
        }, routes || {}) })
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        return { server: server, client: client, stored: stored }
    }

    function openSection(routes) {
        const f = testCase.connect(routes)
        const section = createTemporaryObject(sectionComponent, testCase.Window.window.contentItem, { client: f.client })
        return Object.assign({ section: section }, f)
    }

    function toggleOf(section, kind, channel) { return findChild(section, "settingsMessages-" + kind + "-" + channel) }

    function setRoutes(server, routes) { server.routes = Object.assign({}, server.routes, routes) }

    function test_each_kind_has_its_words_and_its_switches() {
        const f = openSection()
        tryCompare(f.section.kindsRepeater, "count", 4)
        const cards = [0, 1, 2, 3].map(index => f.section.kindsRepeater.itemAt(index))
        compare(cards.map(card => findChild(card, "settingsMessagesTitle").text), ["New episodes", "Invitations", "Library scans", "Security"])
        compare(f.section.pushNote.text, "Push notifications come to the browsers in which you turned them on.")
        verify(f.section.pushNote.visible)
        verify(!f.section.loadingLabel.visible && !f.section.errorLabel.visible)

        const push = toggleOf(f.section, "podcasts", "push")
        compare(reader.read(push), Object.assign(reader.read(push), { role: "Switch", name: "New episodes, Push" }))
        verify(reader.read(push).states.includes("checked"))
        compare(reader.read(toggleOf(f.section, "podcasts", "email")).name, "New episodes, Email")
        verify(!reader.read(toggleOf(f.section, "podcasts", "email")).states.includes("checked"))
        compare(reader.read(toggleOf(f.section, "podcasts", "in_app")).name, "New episodes, In the app")
        compare(toggleOf(f.section, "security", "in_app"), null)
        compare(toggleOf(f.section, "podcasts", "webhook"), null)
    }

    function test_without_push_nothing_is_said_of_it() {
        const f = openSection({ [testCase.path]: testCase.storedChoices().map(choice => Object.assign(choice, { isOffered: choice.isOffered && choice.channel !== "push" })) })
        tryCompare(f.section.kindsRepeater, "count", 4)
        verify(!f.section.pushNote.visible)
        compare(toggleOf(f.section, "podcasts", "push"), null)
    }

    function test_a_press_on_the_word_changes_the_choice() {
        const f = openSection()
        tryCompare(f.section.kindsRepeater, "count", 4)
        const email = toggleOf(f.section, "podcasts", "email")
        // A click goes to nothing before the cards have their places.
        waitForRendering(f.section)
        mouseClick(email.label)
        verify(email.checked)
        tryVerify(() => f.server.last("PUT", testCase.path) !== null)
        compare(f.server.last("PUT", testCase.path).body, { preferences: [{ category: "podcasts", channel: "email", enabled: true }] })
        const reads = f.server.reads(testCase.path)
        f.client.change(["notifications"])
        tryVerify(() => f.server.reads(testCase.path) > reads)
        compare(toggleOf(f.section, "podcasts", "email"), email)
        verify(email.checked)
    }

    function test_the_switches_are_reached_and_pressed_by_key() {
        const f = openSection()
        tryCompare(f.section.kindsRepeater, "count", 4)
        toggleOf(f.section, "podcasts", "in_app").forceActiveFocus()
        const stops = []
        for (let presses = 0; presses < 3; ++presses) {
            keyClick(Qt.Key_Tab)
            stops.push(reader.read(testCase.Window.window.activeFocusItem).name)
        }
        compare(stops, ["New episodes, Push", "New episodes, Email", "Invitations, In the app"])
        keyClick(Qt.Key_Space)
        tryVerify(() => f.server.last("PUT", testCase.path) !== null)
        compare(f.server.last("PUT", testCase.path).body, { preferences: [{ category: "party", channel: "in_app", enabled: false }] })
        verify(toggleOf(f.section, "party", "in_app").activeFocus)
        verify(!toggleOf(f.section, "party", "in_app").checked)
    }

    function test_a_change_on_another_device_shows() {
        const f = openSection()
        tryCompare(f.section.kindsRepeater, "count", 4)
        f.stored.find(choice => choice.category === "podcasts" && choice.channel === "push").enabled = false
        f.client.change(["notifications"])
        tryVerify(() => !toggleOf(f.section, "podcasts", "push").checked)
    }

    function test_two_quick_presses_end_in_the_last_one() {
        const f = openSection()
        tryCompare(f.section.kindsRepeater, "count", 4)
        const push = toggleOf(f.section, "podcasts", "push")
        f.server.slow = [testCase.path]
        push.toggle()
        verify(!push.checked)
        push.toggle()
        verify(push.checked)
        push.toggle()
        verify(!push.checked)
        tryCompare(f.server.held, "length", 1)
        wait(50)
        verify(!push.checked)
        f.server.release()
        tryVerify(() => f.server.calls("PUT", testCase.path).length === 3)
        compare(f.server.calls("PUT", testCase.path).map(call => call.body.preferences[0].enabled), [false, true, false])
        wait(100)
        verify(!push.checked)
        verify(!f.stored.find(choice => choice.category === "podcasts" && choice.channel === "push").enabled)
    }

    function test_a_refused_change_goes_back_and_says_so_beside_its_kind() {
        const f = openSection({ ["PUT " + testCase.path]: { ok: false, status: 500, data: null, error: "" } })
        tryCompare(f.section.kindsRepeater, "count", 4)
        const push = toggleOf(f.section, "podcasts", "push")
        const error = findChild(f.section, "settingsMessagesError-podcasts")
        reader.spoken()
        push.toggle()
        verify(!push.checked)
        tryVerify(() => error.visible)
        compare(error.text, "Could not change this choice. Try again.")
        const spoken = []
        tryVerify(() => spoken.push(...reader.spoken()) > 0)
        compare(spoken, ["Could not change this choice. Try again."])
        verify(push.checked)
        verify(!findChild(f.section, "settingsMessagesError-party").visible)

        setRoutes(f.server, { ["PUT " + testCase.path]: { updated: true } })
        push.toggle()
        verify(!error.visible)
        verify(!push.checked)
    }

    function test_kinds_that_cannot_be_read_offer_a_retry() {
        const f = openSection({ [testCase.path]: { ok: false, status: 500, data: null, error: "" } })
        verify(f.section.loadingLabel.visible)
        compare(f.section.loadingLabel.text, "Loading the kinds of notifications…")
        tryVerify(() => f.section.errorLabel.visible)
        compare(f.section.errorLabel.text, "Could not load the kinds of notifications.")
        verify(!f.section.loadingLabel.visible)
        compare(f.section.kindsRepeater.count, 0)

        setRoutes(f.server, { [testCase.path]: () => f.stored })
        f.section.retryButton.forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryCompare(f.section.kindsRepeater, "count", 4)
        verify(!f.section.errorLabel.visible && !f.section.retryButton.visible)
    }

    function test_nothing_is_cut_in_a_narrow_window_data() {
        return [{ tag: "narrow", width: 320, scale: 1 }, { tag: "narrow with large text", width: 320, scale: 1.3 }, { tag: "wide with large text", width: 640, scale: 1.3 }]
    }

    function test_nothing_is_cut_in_a_narrow_window(data) {
        DesktopTheme.textScale = data.scale
        const f = openSection()
        f.section.width = data.width
        tryCompare(f.section.kindsRepeater, "count", 4)
        waitForRendering(f.section)
        for (const kind of ["podcasts", "party", "background_jobs", "security"]) {
            const card = findChild(f.section, "settingsMessages-" + kind)
            for (const channel of ["in_app", "push", "email"]) {
                const toggle = toggleOf(f.section, kind, channel)
                if (toggle === null) continue
                verify(!toggle.label.truncated, kind + " " + channel)
                const at = toggle.mapToItem(card, toggle.width, toggle.height)
                verify(at.x < card.width - card.padding + 0.5, kind + " " + channel + " ends at " + at.x)
                verify(at.y < card.height - card.padding + 0.5, kind + " " + channel + " ends at " + at.y)
            }
        }
    }

    function openShell(f) {
        setRoutes(f.server, {
            "GET /api/libraries": [], "GET /api/user/settings": [], "GET /api/user/sidebar-config/music": { sections: [] },
            "GET /api/notifications/unread-count": { count: 1 },
            "GET /api/notifications/": { ok: true, status: 200, error: "", data: { nextCursor: null, data: [
                { publicId: "m1", category: "podcasts", eventType: "podcast.new_episodes", title: "Harbour Talk", body: "Ghita Nørby on the last ferry to Ærø",
                  party: null, podcast: { show: "talk", episode: "ferry" }, isRead: false, createdAt: "2026-12-30T08:00:00+00:00" }
            ] } }
        })
        testCase.desktopClient = f.client
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, { client: f.client, auth: ({ authenticated: true }) })
        tryVerify(() => shell.routeView.currentScreen !== null)
        return shell
    }

    function choose(shell) {
        shell.sidebar.notificationsButton.forceActiveFocus()
        shell.sidebar.notificationsButton.activate()
        tryVerify(() => shell.notificationsPanel.activeFocus)
        shell.notificationsPanel.choicesButton.forceActiveFocus()
        keyClick(Qt.Key_Return)
        verify(!shell.notificationCenter.panelOpen)
        compare(shell.router.route, "/settings")
    }

    /** Where the heading of the notifications stands in the view of the page, which moves by whole pixels. */
    function topOf(page) { return Math.round(page.messagesPart.mapToItem(page.scrollArea, 0, 0).y) }

    function test_the_list_leads_to_the_choices() {
        const f = connect()
        // What stands above the notifications comes after them.
        f.server.slow = ["/api/user/settings", "/api/user/audio-preferences/", "/api/user/theme-mood/"]
        const shell = openShell(f)
        choose(shell)
        const page = shell.routeView.currentScreen
        tryCompare(page.messagesSection.kindsRepeater, "count", 4)
        tryVerify(() => topOf(page) === 24)
        const before = page.messagesPart.y
        f.server.release()
        tryVerify(() => page.messagesPart.y !== before)
        waitForRendering(page)
        compare(topOf(page), 24)
        verify(page.messagesPart.activeFocus)
        compare(reader.read(page.messagesPart).name, "Notifications")
        verify(!DesktopKeys.showsFocus(page.scrollArea), "a ring around the page")

        keyClick(Qt.Key_Tab)
        compare(reader.read(testCase.Window.window.activeFocusItem).name, "New episodes, In the app")
        compare(topOf(page), 24)
        verify(!page.messagesPart.activeFocusOnTab)
    }

    function test_the_choices_open_again_on_the_same_page() {
        const shell = openShell(connect())
        choose(shell)
        const page = shell.routeView.currentScreen
        tryCompare(page.messagesSection.kindsRepeater, "count", 4)
        tryVerify(() => topOf(page) === 24)
        const view = page.scrollArea.flickableItem

        // Who scrolls stays where they went, whatever changes above.
        view.contentY = 100
        page.contentColumn.children[1].spacing = 40
        waitForRendering(page)
        compare(view.contentY, 100)

        const pages = shell.router.historyLength
        choose(shell)
        compare(shell.routeView.currentScreen, page)
        tryVerify(() => topOf(page) === 24)
        compare(shell.router.historyLength, pages)
        verify(page.messagesPart.activeFocus)
    }
}
