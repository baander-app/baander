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
    implicitHeight: 78
    radius: DesktopTheme.radius.lg
    color: root.active ? DesktopTheme.color.highlight : DesktopTheme.color.card
    border.width: 1
    border.color: root.active ? DesktopTheme.color.primary : DesktopTheme.color.border

    function formatBitrate(bitrate) {
        const value = Number(bitrate);
        if (!isFinite(value) || value <= 0) return "";
        return value >= 1000 ? (value / 1000).toFixed(1) + " Mbps" : Math.round(value) + " kbps";
    }

    function metaText() {
        const stream = root.station.streams && root.station.streams.length > 0 ? root.station.streams[0] : {};
        const genres = root.station.genres ? root.station.genres.slice(0, 3).join(", ") : "";
        return [root.station.language, String(stream.format || "").toUpperCase(), root.formatBitrate(stream.bitrate), genres]
            .filter(part => part).join(" · ");
    }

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
            text: root.metaText()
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
            variant: root.starred ? "secondary" : "ghost"
            onClicked: root.starToggleRequested()
        }

        DesktopButton {
            id: playButton
            objectName: "radioPlayButton"
            width: 86
            size: "sm"
            text: root.stoppable ? "Stop" : "Play"
            iconName: root.stoppable ? "stop" : "play"
            variant: root.stoppable ? "secondary" : "primary"
            onClicked: DesktopRadio.toggle(root.station)
        }
    }
}
