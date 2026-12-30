import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A chapter of a book or an episode: its number, which gives way to the sign of what a press does, its name, and the time it begins at.
 * `current` is the one that plays or that the member stopped in.
 */
FocusScope {
    id: root
    property var chapter: ({})
    property bool current: false

    readonly property bool pointed: pointer.containsMouse || DesktopKeys.showsFocus(root)
    readonly property color quietColor: root.current || pointer.containsMouse ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground

    signal pressed()

    implicitHeight: DesktopTheme.scaled(48)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.chapter.number, root.chapter.name, root.chapter.startText].join(", ")
    Accessible.selectable: true
    Accessible.selected: root.current
    Accessible.onPressAction: root.pressed()

    Keys.onPressed: event => {
        if (!DesktopKeys.presses(event)) return;
        root.pressed();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.current ? DesktopTheme.color.selected : pointer.containsMouse ? DesktopTheme.color.hover : "transparent"
    }

    Item {
        id: mark
        width: DesktopTheme.scaled(48)
        height: parent.height

        DesktopText {
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            visible: !root.pointed
            text: String(root.chapter.number || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.monoSm
            color: root.quietColor
        }

        DesktopIcon {
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            visible: root.pointed
            name: "play"
            filled: true
            size: 14
        }
    }

    DesktopText {
        anchors.left: mark.right
        anchors.leftMargin: 16
        anchors.right: startText.left
        anchors.rightMargin: 16
        anchors.verticalCenter: parent.verticalCenter
        text: String(root.chapter.name || "")
        Accessible.ignored: true
        fontWeight: root.current ? 500 : DesktopTheme.text.body.weight
    }

    DesktopText {
        id: startText
        anchors.right: parent.right
        anchors.rightMargin: 16
        anchors.verticalCenter: parent.verticalCenter
        text: String(root.chapter.startText || "")
        Accessible.ignored: true
        typeRole: DesktopTheme.text.monoSm
        color: root.quietColor
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.pressed();
        }
    }

    DesktopFocusRing { inset: true }
}
