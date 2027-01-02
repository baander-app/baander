import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Sets or removes the bookmark of a page at its own corner, or opens its note. A page that has one shows its ribbon itself. The
 * outline of a new one shows for a mouse that is near and for the focus, and a finger finds the corner without it.
 */
FocusScope {
    id: root
    property string label: ""
    property bool on: false
    /** The mouse is near the corner. */
    property bool near: false
    /** The upper bar has a button for the same page, which is enough for the keys and for a screen reader. */
    property bool repeated: false
    /** Whether a press counts. While the bars rest, the corner belongs to the tap that turns. */
    property bool pressable: true

    readonly property alias sign: sign

    signal clicked()

    width: 44
    height: 44
    activeFocusOnTab: !root.repeated

    Accessible.role: Accessible.Button
    Accessible.name: root.label
    Accessible.ignored: root.repeated
    Accessible.onPressAction: root.clicked()

    BookmarkSign {
        id: sign
        anchors.horizontalCenter: parent.horizontalCenter
        visible: !root.on && (root.near || ring.visible)
        faint: true
        lit: mouse.containsMouse
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        enabled: root.pressable
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: root.clicked()
    }

    DesktopFocusRing {
        id: ring
        onPaper: true
    }

    Keys.onPressed: event => {
        if (!DesktopKeys.presses(event)) return;
        root.clicked();
        event.accepted = true;
    }
}
