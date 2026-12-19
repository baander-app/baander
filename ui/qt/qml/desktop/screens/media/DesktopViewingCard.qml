import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Continue-watching/up-next card for a movie or episode viewing item. */
FocusScope {
    id: root
    property var item: ({})
    property bool resume: true

    readonly property string title: root.item && root.item.title ? String(root.item.title) : "Untitled"
    readonly property string seriesTitle: root.item && root.item.seriesTitle ? String(root.item.seriesTitle) : ""
    readonly property string posterUrl: root.item && root.item.posterUrl ? String(root.item.posterUrl) : ""
    readonly property string episodeLabel: root.buildEpisodeLabel()
    readonly property string resumeText: root.buildResumeText()
    readonly property bool isMovie: root.item && String(root.item.titleKind) === "movie"
    readonly property string detailsPath: root.buildDetailsPath()

    readonly property alias poster: posterArt
    readonly property alias titleText: titleLabel
    readonly property alias playButton: playButtonItem
    readonly property alias detailsButton: detailsButtonItem

    signal playRequested(var item)
    signal detailsRequested(var item)

    width: 156
    height: 288
    activeFocusOnTab: true

    function formatDuration(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "0:00";
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = value => value < 10 ? "0" + value : String(value);
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function buildEpisodeLabel() {
        const season = root.item ? root.item.seasonNumber : null;
        const episode = root.item ? root.item.episodeNumber : null;
        if (season === null || season === undefined || episode === null || episode === undefined) return "";
        const pad = value => Number(value) < 10 ? "0" + Number(value) : String(value);
        return "S" + pad(season) + " E" + pad(episode);
    }

    function buildResumeText() {
        if (!root.resume) return "";
        const position = Number(root.item && root.item.positionSeconds);
        if (!isFinite(position) || position <= 0) return "";
        return "Resume at " + root.formatDuration(position);
    }

    function buildDetailsPath() {
        const kind = root.item && root.item.titleKind ? String(root.item.titleKind) : "";
        const id = root.item && root.item.titleId ? String(root.item.titleId) : "";
        if (id.length === 0) return "";
        return kind === "movie" ? "/movies/" + encodeURIComponent(id)
            : "/tv/episodes/" + encodeURIComponent(id);
    }

    function activate() {
        root.playRequested(root.item);
    }

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.activate();
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate();
            event.accepted = true;
        }
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.color: DesktopTheme.color.border
        border.width: 1
    }

    Column {
        anchors.fill: parent
        anchors.margins: 8
        spacing: 5

        Rectangle {
            width: parent.width
            height: 204
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.muted
            clip: true

            DesktopArtwork {
                id: posterArt
                anchors.fill: parent
                source: root.posterUrl
                iconName: root.isMovie ? "movies" : "tv"
                iconSize: 28
            }
        }

        DesktopText {
            width: parent.width
            visible: root.seriesTitle.length > 0
            text: root.seriesTitle
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        DesktopText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: DesktopTheme.text.bodySm
            font.weight: 500
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
        }

        DesktopText {
            width: parent.width
            visible: text.length > 0
            text: root.episodeLabel.length > 0 ? root.episodeLabel : root.resumeText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        Row {
            width: parent.width
            spacing: 4

            DesktopButton {
                id: playButtonItem
                objectName: "viewingPlayButton"
                width: Math.max(60, detailsButtonItem.visible ? parent.width - detailsButtonItem.width - 4 : parent.width)
                height: 26
                text: root.resume ? "Resume" : "Play"
                iconName: "play"
                size: "sm"
                variant: "secondary"
                onClicked: root.activate()
            }

            DesktopButton {
                id: detailsButtonItem
                objectName: "viewingDetailsButton"
                visible: root.detailsPath.length > 0
                width: 64
                height: 26
                text: "Details"
                size: "sm"
                variant: "ghost"
                onClicked: root.detailsRequested(root.item)
            }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 100
        radius: DesktopTheme.focus.ringOffset + DesktopTheme.radius.lg
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }
}
