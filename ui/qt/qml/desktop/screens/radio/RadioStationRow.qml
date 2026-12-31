import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One radio station with its logo, format and genres, a star, and Play or Stop. */
Rectangle {
    id: root
    property var station: ({})
    property bool starred: false

    signal starToggleRequested()

    readonly property alias starButton: starButton
    readonly property alias playButton: playButton
    readonly property bool active: DesktopRadio.stationId.length > 0 && DesktopRadio.stationId === root.station.publicId
    readonly property bool stoppable: root.active && DesktopRadio.state !== "failed"

    implicitWidth: 600
    implicitHeight: DesktopTheme.scaled(78)
    radius: DesktopTheme.radius.lg
    color: root.active ? DesktopTheme.color.highlight : DesktopTheme.color.card
    border.width: 1
    border.color: root.active ? DesktopTheme.color.primary : DesktopTheme.color.border

    DesktopArtwork {
        id: logo
        x: 12
        anchors.verticalCenter: parent.verticalCenter
        width: 44
        height: 44
        source: String(root.station.logo || "")
        iconName: "radio"
    }

    Column {
        anchors.left: logo.right
        anchors.leftMargin: 12
        anchors.right: actions.left
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter
        spacing: 3

        Row {
            width: parent.width
            spacing: 6

            DesktopText {
                width: Math.min(implicitWidth, parent.width - (statusBadge.visible ? statusBadge.width + 6 : 0))
                text: String(root.station.name || "Station")
                typeRole: DesktopTheme.text.bodySm
                fontWeight: 500
                color: DesktopTheme.color.foreground
            }

            DesktopBadge {
                id: statusBadge
                objectName: "radioStationStatus"
                visible: root.active
                text: DesktopRadio.statusText
                variant: DesktopRadio.state === "failed" ? "danger" : (DesktopRadio.state === "playing" ? "success" : "info")
            }
        }

        DesktopText {
            width: parent.width
            text: String(root.station.streamText || "")
            visible: text.length > 0
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            width: parent.width
            text: String(root.station.country || "")
            visible: text.length > 0
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    Row {
        id: actions
        anchors.right: parent.right
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter
        spacing: 8

        DesktopIconButton {
            id: starButton
            objectName: "radioStarButton"
            anchors.verticalCenter: parent.verticalCenter
            size: "iconSm"
            iconName: "star"
            tooltip: root.starred ? "Unstar station" : "Star station"
            accessibleName: "Star station"
            Accessible.name: "Star " + String(root.station.name || "station")
            variant: "ghost"
            twoState: true
            checked: root.starred
            onClicked: root.starToggleRequested()
        }

        DesktopButton {
            id: playButton
            objectName: "radioPlayButton"
            // Play and Stop take the same room.
            width: DesktopTheme.scaled(64)
            size: "sm"
            text: root.stoppable ? "Stop" : "Play"
            Accessible.name: text + " " + String(root.station.name || "station")
            variant: root.stoppable ? "secondary" : "primary"
            onClicked: DesktopRadio.toggle(root.station)
        }
    }
}
