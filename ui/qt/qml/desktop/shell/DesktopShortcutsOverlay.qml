import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Modal keyboard-shortcut help overlay for the desktop shell. */
FocusScope {
    id: root
    property bool open: false
    /** `DesktopShortcuts.groups` */
    property var groups: []

    property alias closeButton: closeButton
    property alias panel: dialogPanel
    signal closeRequested()

    visible: open
    enabled: open
    z: 2000

    Accessible.role: Accessible.Dialog
    Accessible.name: "Keyboard shortcuts"
    Accessible.focusable: true

    function requestClose() { root.closeRequested(); }

    TabFence {
        scope: root
        active: root.open
    }

    Rectangle {
        anchors.fill: parent
        color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                       DesktopTheme.color.background.b, 0.6)
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onClicked: root.requestClose()
            onWheel: wheel => wheel.accepted = true
        }
    }

    Rectangle {
        id: dialogPanel
        objectName: "desktopShortcutsPanel"
        anchors.centerIn: parent
        width: Math.min(760, parent.width - 64)
        height: Math.min(parent.height - 48, body.implicitHeight + heading.height + footer.height + 64)
        radius: DesktopTheme.radius.xl
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1

        MouseArea { anchors.fill: parent }

        Item {
            id: heading
            x: 24
            y: 20
            width: parent.width - 48
            height: DesktopTheme.scaled(32)

            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: "Keyboard shortcuts"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
            }

            DesktopIconButton {
                id: closeButton
                objectName: "desktopShortcutsClose"
                anchors.right: parent.right
                anchors.verticalCenter: parent.verticalCenter
                iconName: "close"
                tooltip: "Close"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.requestClose()
            }
        }

        DesktopScrollArea {
            anchors.top: heading.bottom
            anchors.topMargin: 12
            anchors.bottom: footer.top
            anchors.bottomMargin: 12
            anchors.left: parent.left
            anchors.right: parent.right

            Row {
                id: body
                x: 24
                width: dialogPanel.width - 48
                spacing: 32

                readonly property int half: Math.ceil(root.groups.length / 2)

                Repeater {
                    model: [root.groups.slice(0, body.half), root.groups.slice(body.half)]
                    delegate: Column {
                        id: column
                        readonly property var columnGroups: modelData
                        width: (body.width - body.spacing) / 2
                        spacing: 16

                        Repeater {
                            model: column.columnGroups
                            delegate: DesktopShortcutGroup {
                                width: column.width
                                content: modelData
                            }
                        }
                    }
                }
            }
        }

        DesktopText {
            id: footer
            x: 24
            anchors.bottom: parent.bottom
            anchors.bottomMargin: 16
            text: "Single keys work when no text field is focused."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape) root.requestClose()
        // The page behind the dialog gets no keys, but the shell closes the dialog with "?".
        event.accepted = event.text !== "?" && event.key !== Qt.Key_Tab && event.key !== Qt.Key_Backtab
    }

    onOpenChanged: {
        if (open) Qt.callLater(function() { root.forceActiveFocus(); });
    }
}
