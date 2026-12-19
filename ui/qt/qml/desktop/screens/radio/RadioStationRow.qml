import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One radio station row with star and play/stop actions. */
Rectangle {
    id: root
    property var station: ({})
    property bool starred: false
    property bool active: false
    property bool playing: false
    property bool failed: false

    signal starToggleRequested(string stationId)
    signal playRequested(var station)
    signal stopRequested()

    readonly property alias starButton: starButton
    readonly property alias playButton: playButton
    readonly property string stationId: station && station.publicId ? String(station.publicId) : ""
    readonly property string stationName: station && station.name ? String(station.name) : "Station"
    readonly property var streams: station && station.streams && Array.isArray(station.streams) ? station.streams : []

    width: parent ? parent.width : 600
    height: 78
    radius: DesktopTheme.radius.lg
    color: active ? DesktopTheme.color.highlight : DesktopTheme.color.card
    border.width: 1
    border.color: active ? DesktopTheme.color.primary : DesktopTheme.color.border

    function formatBitrate(bitrate) {
        const value = Number(bitrate);
        if (!isFinite(value) || value <= 0) return "";
        if (value >= 1000) return (value / 1000).toFixed(1) + " Mbps";
        return Math.round(value) + " kbps";
    }

    function metaText() {
        if (!station) return "";
        const parts = [];
        if (station.language) parts.push(String(station.language));
        if (streams.length > 0) {
            const stream = streams[0];
            const fmt = stream.format ? String(stream.format).toUpperCase() : "";
            const rate = root.formatBitrate(stream.bitrate);
            if (fmt.length > 0 && rate.length > 0) parts.push(fmt + " · " + rate);
            else if (fmt.length > 0) parts.push(fmt);
            else if (rate.length > 0) parts.push(rate);
        }
        return parts.join(" · ");
    }

    function genreText() {
        if (!station || !station.genres || !Array.isArray(station.genres) || station.genres.length === 0) return "";
        return station.genres.slice(0, 3).join(", ");
    }

    Row {
        anchors.fill: parent
        anchors.leftMargin: 12
        anchors.rightMargin: 12
        spacing: 12

        Rectangle {
            width: 44
            height: 44
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.secondary
            anchors.verticalCenter: parent.verticalCenter

            Image {
                id: logoImage
                anchors.fill: parent
                anchors.margins: 1
                source: root.station && root.station.logo ? String(root.station.logo) : ""
                visible: status === Image.Ready
                asynchronous: true
                cache: false
                fillMode: Image.PreserveAspectCrop
            }

            DesktopIcon {
                anchors.centerIn: parent
                visible: !logoImage.visible
                name: "radio"
                size: 18
                color: DesktopTheme.color.mutedForeground
            }
        }

        Column {
            width: Math.max(0, parent.width - 44 - 44 - 160)
            anchors.verticalCenter: parent.verticalCenter
            spacing: 3

            Row {
                width: parent.width
                spacing: 6

                DesktopText {
                    width: Math.max(0, parent.width - (activeBadge.visible ? activeBadge.width + 6 : 0))
                    text: root.stationName
                    typeRole: DesktopTheme.text.bodySm
                    font.weight: 500
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopBadge {
                    id: activeBadge
                    visible: root.active
                    text: root.failed ? "Unavailable" : (root.playing ? "LIVE" : "Loading")
                    variant: root.failed ? "danger" : (root.playing ? "success" : "info")
                }
            }

            DesktopText {
                width: parent.width
                text: {
                    const meta = root.metaText();
                    const genres = root.genreText();
                    if (meta.length > 0 && genres.length > 0) return meta + " · " + genres;
                    return meta.length > 0 ? meta : genres;
                }
                visible: text.length > 0
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            DesktopText {
                width: parent.width
                text: root.station ? String(root.station.country || "") : ""
                visible: text.length > 0
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }

        Row {
            anchors.verticalCenter: parent.verticalCenter
            spacing: 8

            DesktopButton {
                id: starButton
                objectName: "radioStarButton"
                iconOnly: true
                size: "sm"
                iconName: "star"
                variant: root.starred ? "secondary" : "ghost"
                onClicked: root.starToggleRequested(root.stationId)
            }

            DesktopButton {
                id: playButton
                objectName: "radioPlayButton"
                width: 86
                size: "sm"
                text: root.active && root.playing ? "Stop" : "Play"
                iconName: root.active && root.playing ? "" : "play"
                variant: root.active && root.playing ? "secondary" : "primary"
                onClicked: {
                    if (root.active && root.playing) root.stopRequested();
                    else root.playRequested(root.station);
                }
            }
        }
    }
}
