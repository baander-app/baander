import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property alias radius: ring.radius
    property alias focusRing: ring
    readonly property bool focused: activeFocus
    property bool spaceActivates: true
    signal activated()

    focus: false
    activeFocusOnTab: true
    scale: activeFocus ? Theme.focus.scale : 1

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
            root.activated();
            event.accepted = true;
        }
    }
}
