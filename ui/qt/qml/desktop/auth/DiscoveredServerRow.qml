import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

/** One server found on the network. Everything it shows was announced by the network. */
Rectangle {
    id: root
    property var server: ({})
    signal chosen()

    implicitHeight: column.implicitHeight + 16
    height: implicitHeight
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.secondary
    border.width: 1
    border.color: mouse.containsMouse ? DesktopTheme.color.inputBoundary : DesktopTheme.color.border
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.server.name, root.server.url, "announced by " + root.server.address,
                      root.server.encrypted === false ? "unencrypted" : ""].filter(part => part).join(", ")
    Accessible.onPressAction: root.chosen()

    Keys.onPressed: event => {
        if (!DesktopKeys.activates(event)) return
        root.chosen()
        event.accepted = true
    }

    DesktopFocusRing { controlRadius: root.radius }

    Column {
        id: column
        x: 12
        y: 8
        width: parent.width - 24

        DesktopText {
            objectName: "serverName"
            width: parent.width
            textFormat: Text.PlainText
            text: root.server.name
            typeRole: DesktopTheme.text.body
            fontWeight: DesktopTheme.font.weightMedium
        }

        DesktopText {
            objectName: "serverUrl"
            width: parent.width
            textFormat: Text.PlainText
            text: root.server.url
            typeRole: DesktopTheme.text.bodySm
            mono: true
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            objectName: "serverAddress"
            width: parent.width
            textFormat: Text.PlainText
            text: "Announced by " + root.server.address
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            objectName: "serverVersion"
            width: parent.width
            textFormat: Text.PlainText
            text: "v" + root.server.version
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            objectName: "serverUnencrypted"
            width: parent.width
            visible: root.server.encrypted === false
            text: "Unencrypted: HTTP on the local network"
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.warning
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: root.chosen()
    }
}
