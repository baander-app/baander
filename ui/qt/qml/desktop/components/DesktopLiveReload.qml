import QtQuick

/**
 * Reads a page's data again when the server reports a change in one of the data families it shows.
 * Declare it as a direct child of the page, so it counts as shown exactly while the page is.
 *
 * `reload` takes a `done(ok)` callback and must call it once. It passes true when the page shows
 * the answer and false when the read failed or the page dropped the answer; a false read is
 * repeated with a growing delay.
 *
 * While `held`, nothing is read and `newerAvailable` tells the page that the server has newer
 * data. Hold it during unsaved edits and during the page's own writes, and drop the answer of a
 * read that began before either.
 */
Item {
    id: root

    property var live: typeof desktopLive !== "undefined" ? desktopLive : null
    property var families: []
    property var reload: null
    /** Reads again at this interval while shown, for data whose changes the server does not announce. */
    property int sampleInterval: 0
    property bool held: false

    readonly property bool shown: root.visible && Window.window !== null && Window.window.visible
        && Window.window.visibility !== Window.Minimized
    readonly property bool stale: gate.stale
    readonly property bool newerAvailable: root.held && gate.stale

    readonly property bool mayRead: root.shown && !root.held && !gate.reading
        && root.live !== null && root.live.ready === true
    readonly property bool sampling: root.sampleInterval > 0 && root.mayRead
        && root.families.some(family => root.live.families.indexOf(family) >= 0)

    /** The account may no longer see this; the page must drop what it still shows. */
    function refused(response) {
        return response !== null && response !== undefined && (response.status === 403 || response.status === 404)
    }

    /** Tells whether an answer changes what the page shows; assigning an equal model rebuilds its rows. */
    function differs(shown, answer) {
        return JSON.stringify(shown) !== JSON.stringify(answer)
    }

    width: 0
    height: 0

    onMayReadChanged: gate.open()
    onShownChanged: if (!root.shown && root.sampleInterval > 0) gate.stale = true
    Component.onCompleted: {
        if (!root.live || typeof root.live.isFamily !== "function") return
        for (const family of root.families) {
            if (!root.live.isFamily(family)) console.warn("Unknown live data family:", family)
        }
    }

    Connections {
        target: root.live
        function onChanged(families) {
            if (!root.families.some(family => families.indexOf(family) >= 0)) return
            gate.stale = true
            gate.open()
        }
    }

    Timer {
        running: root.sampling
        interval: root.sampleInterval
        repeat: true
        onTriggered: {
            gate.stale = true
            gate.open()
        }
    }

    // Collects the changes of one server operation into one read, and spaces reads in a burst.
    Timer {
        id: gate

        readonly property int collectMs: 100
        readonly property int spacingMs: 500
        readonly property int maxRetryMs: 30000
        property bool stale: false
        property bool reading: false
        property int failures: 0
        property int serial: 0
        property double earliest: 0

        function open() {
            if (!gate.stale || !root.mayRead || gate.running) return
            gate.interval = Math.max(gate.collectMs, gate.earliest - Date.now())
            gate.start()
        }

        function finish(serial, ok) {
            if (serial !== gate.serial) return
            ++gate.serial
            answerDeadline.stop()
            if (ok) {
                gate.failures = 0
            } else {
                gate.stale = true
                gate.earliest = Date.now() + Math.min(gate.maxRetryMs, 1000 * Math.pow(2, gate.failures))
                ++gate.failures
            }
            gate.reading = false
        }

        onTriggered: {
            if (!gate.stale || !root.mayRead || !root.reload) return
            const serial = ++gate.serial
            gate.stale = false
            gate.reading = true
            gate.earliest = Date.now() + gate.spacingMs
            answerDeadline.restart()
            root.reload(ok => gate.finish(serial, ok === true))
        }
    }

    // Requests have no transfer timeout, and a read that never answers would end all later ones.
    Timer {
        id: answerDeadline
        interval: 30000
        onTriggered: gate.finish(gate.serial, false)
    }
}
