pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme

/**
 * The position in a song or a film between its two times, all in seconds. Left and Right move it while it has the focus,
 * and the pointer drags it. seekRequested() comes once, when the key or the button is let go.
 */
FocusScope {
    id: root
    property real position: 0
    /** 0 while nobody knows it. */
    property real duration: 0
    /** How far it is loaded. */
    property real buffered: 0
    property real stepSeconds: 10
    /** Its name for a screen reader. */
    property string label: "Position"

    /** The place that a key or the pointer has reached until it is let go, below 0 while neither moves it. */
    property real target: -1
    readonly property bool steered: root.target >= 0
    readonly property real shown: Math.max(0, Math.min(root.steered ? root.target : root.position, root.duration > 0 ? root.duration : Infinity))
    readonly property string positionText: root.clock(root.shown)
    readonly property string durationText: root.duration > 0 ? root.clock(root.duration) : "–:––"
    readonly property alias focusRing: ring
    readonly property alias slide: slide
    readonly property alias positionLabel: positionLabel
    readonly property alias durationLabel: durationLabel

    signal seekRequested(real seconds)

    /** "4:03", and "1:04:03" from an hour on. */
    function clock(seconds: real): string {
        const total = isFinite(seconds) ? Math.max(0, Math.floor(seconds)) : 0;
        const pad = value => String(value).padStart(2, "0");
        const minutes = Math.floor(total / 60) % 60;
        const hours = Math.floor(total / 3600);
        return hours > 0 ? hours + ":" + pad(minutes) + ":" + pad(total % 60) : minutes + ":" + pad(total % 60);
    }

    function shareOf(seconds: real): real {
        return root.duration > 0 ? Math.max(0, Math.min(1, seconds / root.duration)) : 0;
    }

    function moveTo(seconds: real) {
        if (root.duration <= 0) return;
        root.target = Math.max(0, Math.min(root.duration, seconds));
    }

    /** One press of a key that comes from another window, to the right with 1 and to the left with -1. Nobody tells when that is let go. */
    function step(direction: int) {
        root.moveTo(root.shown + direction * root.stepSeconds);
        keyRests.restart();
    }

    function letGo() {
        keyRests.stop();
        if (!root.steered) return;
        const reached = root.target;
        root.target = -1;
        root.seekRequested(reached);
    }

    function giveUp() {
        keyRests.stop();
        root.target = -1;
    }

    activeFocusOnTab: true
    implicitWidth: 640
    implicitHeight: Theme.row.listHeight
    onDurationChanged: root.giveUp()
    onActiveFocusChanged: if (!root.activeFocus) root.letGo()

    Accessible.role: Accessible.Slider
    Accessible.name: root.label
    Accessible.description: root.duration > 0 ? root.positionText + " of " + root.durationText : root.positionText
    Accessible.focusable: true
    Accessible.focused: root.activeFocus
    Accessible.onIncreaseAction: root.step(1)
    Accessible.onDecreaseAction: root.step(-1)

    Keys.onPressed: function(event) {
        if (event.key !== Qt.Key_Left && event.key !== Qt.Key_Right) return;
        root.step(event.key === Qt.Key_Right ? 1 : -1);
        // Its release says when it is over.
        keyRests.stop();
        event.accepted = true;
    }

    Keys.onReleased: function(event) {
        if ((event.key !== Qt.Key_Left && event.key !== Qt.Key_Right) || event.isAutoRepeat) return;
        root.letGo();
        event.accepted = true;
    }

    Timer {
        id: keyRests
        interval: 400
        onTriggered: root.letGo()
    }

    Rectangle {
        anchors.fill: parent
        radius: Theme.radius.lg
        color: Theme.color.muted
    }

    FocusRing {
        id: ring
        target: root
        radius: Theme.radius.lg
    }

    component Time: TypeText {
        anchors.verticalCenter: parent.verticalCenter
        typeRole: Theme.text.monoSm
        color: Theme.color.stateMutedForeground
        Accessible.ignored: true
    }

    Time {
        id: positionLabel
        anchors.left: parent.left
        anchors.leftMargin: Theme.space.md
        text: root.positionText
    }

    Slide {
        id: slide
        anchors.left: positionLabel.right
        anchors.right: durationLabel.left
        anchors.leftMargin: 28
        anchors.rightMargin: 28
        anchors.verticalCenter: parent.verticalCenter
        enabled: root.duration > 0
        share: root.shareOf(root.shown)
        loaded: root.shareOf(root.buffered)
        onMovedTo: share => root.moveTo(share * root.duration)
        onLetGo: root.letGo()
        onGivenUp: root.giveUp()
    }

    Time {
        id: durationLabel
        anchors.right: parent.right
        anchors.rightMargin: Theme.space.md
        text: root.durationText
    }
}
