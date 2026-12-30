import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A file of a book: its name, and below it what plays of it, or why nothing does, and its folder. `checkable` makes it a checkbox. */
FocusScope {
    id: root
    property var file: ({})
    property bool checkable: false
    property bool checked: false

    /** With Shift it stands for all files from the one that was pressed before. */
    signal pressed(bool withShift)

    implicitHeight: DesktopTheme.scaled(48)
    activeFocusOnTab: root.checkable

    Accessible.role: root.checkable ? Accessible.CheckBox : Accessible.ListItem
    Accessible.name: [root.file.name, root.file.factsText].join(", ")
    Accessible.checkable: root.checkable
    Accessible.checked: root.checked
    Accessible.onPressAction: if (root.checkable) root.pressed(false)
    Accessible.onToggleAction: if (root.checkable) root.pressed(false)

    Keys.onPressed: event => {
        if (!root.checkable || !DesktopKeys.presses(event)) return;
        root.pressed((event.modifiers & Qt.ShiftModifier) !== 0);
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.checkable && pointer.containsMouse ? DesktopTheme.color.hover : "transparent"
    }

    Rectangle {
        id: box
        x: 8
        anchors.verticalCenter: parent.verticalCenter
        visible: root.checkable
        width: 16
        height: 16
        radius: 4
        color: root.checked ? DesktopTheme.color.primary : "transparent"
        border.width: 1
        border.color: root.checked ? DesktopTheme.color.primary : DesktopTheme.color.inputBoundary

        DesktopIcon {
            anchors.centerIn: parent
            name: "check"
            size: 12
            visible: root.checked
            tone: "onPrimary"
        }
    }

    Column {
        anchors.left: parent.left
        anchors.leftMargin: root.checkable ? 34 : 0
        anchors.right: parent.right
        anchors.rightMargin: root.checkable ? 8 : 0
        anchors.verticalCenter: parent.verticalCenter

        DesktopText {
            width: parent.width
            text: String(root.file.name || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.monoSm
        }

        DesktopText {
            width: parent.width
            text: String(root.file.factsText || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        enabled: root.checkable
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: mouse => {
            root.forceActiveFocus();
            root.pressed((mouse.modifiers & Qt.ShiftModifier) !== 0);
        }
    }

    DesktopFocusRing { inset: true }
}
