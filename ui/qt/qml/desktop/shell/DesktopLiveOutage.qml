import QtQuick

/**
 * Times an outage of the live session: `noticeDue` and `entryDue` report one that has lasted, and
 * `ended` its end. An outage starts when the session becomes degraded and lasts until the session
 * is current again or stops. Only ticks while `shown` count, so neither a hidden window nor a
 * suspended computer brings up a notice.
 */
Timer {
    id: root

    property var live: null
    property bool shown: false
    property int noticeAfter: 15000
    property int entryAfter: 120000

    readonly property string liveState: root.live ? root.live.state : "off"
    property double since: 0
    property int counted: 0

    signal noticeDue()
    signal entryDue(double since)
    signal ended()

    interval: 1000
    repeat: true
    running: root.since > 0 && root.shown

    function observe() {
        if (root.liveState === "degraded" && root.since === 0) {
            root.counted = 0
            root.since = Date.now()
        } else if (root.since > 0 && (root.liveState === "current" || root.liveState === "off")) {
            root.since = 0
            root.ended()
        }
    }

    onLiveStateChanged: root.observe()
    Component.onCompleted: root.observe()
    onTriggered: {
        const before = root.counted
        root.counted += root.interval
        if (before < root.noticeAfter && root.counted >= root.noticeAfter) root.noticeDue()
        if (before < root.entryAfter && root.counted >= root.entryAfter) root.entryDue(root.since)
    }
}
