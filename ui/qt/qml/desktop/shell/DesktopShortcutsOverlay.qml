import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Modal keyboard-shortcut help overlay for the desktop shell. */
FocusScope {
    id: root
    property bool open: false
    property var shortcuts: [
        { keys: "Ctrl+K / Ctrl+F", label: "Focus global search" },
        { keys: "Ctrl+B", label: "Collapse or expand the sidebar" },
        { keys: "Ctrl+J", label: "Open or close the Now Playing context panel" },
        { keys: "F1", label: "Show this keyboard shortcut help" },
        { keys: "F11", label: "Toggle full screen" },
        { keys: "Ctrl+Shift+M", label: "Switch between desktop and TV mode" },
        { keys: "Escape", label: "Close dialogs or the context panel" }
    ]

    property alias closeButton: closeButton
    property alias panel: dialogPanel
    signal closeRequested()

    visible: open
    enabled: open
    z: 2000

    function requestClose() { root.closeRequested(); }

    Rectangle {
        anchors.fill: parent
        color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                       DesktopTheme.color.background.b, 0.6)
        MouseArea {
            anchors.fill: parent
            onClicked: root.requestClose()
        }
    }

    Rectangle {
        id: dialogPanel
        objectName: "desktopShortcutsPanel"
        anchors.centerIn: parent
        width: Math.min(520, parent.width - 64)
        height: contentColumn.implicitHeight + 48
        radius: DesktopTheme.radius.xl
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1

        Rectangle {
            anchors.fill: parent
            color: "transparent"
            radius: parent.radius
            MouseArea { anchors.fill: parent }
        }

        Column {
            id: contentColumn
            x: 24
            y: 20
            width: parent.width - 48
            spacing: 12

            Row {
                width: parent.width
                spacing: 12

                DesktopText {
                    width: Math.max(0, parent.width - closeButton.width - 12)
                    text: "Keyboard shortcuts"
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.popoverForeground
                }

                DesktopIconButton {
                    id: closeButton
                    objectName: "desktopShortcutsClose"
                    iconName: "close"
                    tooltip: "Close"
                    size: "iconSm"
                    variant: "ghost"
                    onClicked: root.requestClose()
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            Repeater {
                model: root.shortcuts
                delegate: Row {
                    width: parent.width
                    spacing: 12

                    DesktopBadge {
                        text: String(modelData.keys)
                        variant: "outline"
                    }

                    DesktopText {
                        width: Math.max(0, parent.width - 150)
                        anchors.verticalCenter: parent.verticalCenter
                        text: String(modelData.label)
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.popoverForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            DesktopButton {
                text: "Close"
                variant: "secondary"
                size: "sm"
                onClicked: root.requestClose()
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape) {
            root.requestClose()
            event.accepted = true;
        }
    }

    onOpenChanged: {
        if (open) Qt.callLater(function() { root.forceActiveFocus(); });
    }
}
