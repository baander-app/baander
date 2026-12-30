import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property alias radius: ring.radius
    property alias focusRing: ring
    readonly property bool focused: activeFocus
    property bool spaceActivates: true
    /** A held OK goes on, as for a step of the volume. Otherwise it activates once, since it repeats many times a second. */
    property bool repeats: false
    /** A row over the whole width of a list has no room to grow, and only its ring shows the focus. */
    property bool grows: true
    signal activated()

    focus: false
    activeFocusOnTab: true
    scale: activeFocus && root.grows ? Theme.focus.scale : 1
    Behavior on scale { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }
    // The ring lies over the neighbours, also where the gap to them is narrow.
    z: activeFocus ? 1 : 0

    FocusRing {
        id: ring
        target: root
    }

    TapHandler {
        acceptedButtons: Qt.LeftButton
        onTapped: {
            root.forceActiveFocus();
            root.activated();
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter
                || (event.key === Qt.Key_Space && root.spaceActivates)) {
            if (!event.isAutoRepeat || root.repeats) root.activated();
            event.accepted = true;
        }
    }
}
