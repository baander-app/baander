import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Continue-watching/up-next card for a movie or episode viewing item, matching the web
 * ViewingRows card: the whole card plays the item, with artwork above its labels.
 */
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
    readonly property bool hovered: pointer.containsMouse

    readonly property alias poster: posterArt
    readonly property alias titleText: titleLabel

    signal playRequested(var item)
    signal detailsRequested(var item)

    implicitWidth: 144
    implicitHeight: cardColumn.implicitHeight + 16
    width: implicitWidth
    height: implicitHeight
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

    function activate() {
        root.playRequested(root.item);
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.hovered ? DesktopTheme.color.muted : "transparent"
    }

    Column {
        id: cardColumn
        x: 8
        y: 8
        width: root.width - 16
        spacing: 8

        Rectangle {
            width: parent.width
            height: Math.round(width * 3 / 2)
            radius: DesktopTheme.radius.lg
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
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
        }

        DesktopText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            color: DesktopTheme.color.foreground
            wrapMode: Text.Wrap
            elide: Text.ElideRight
            maximumLineCount: 2
        }

        DesktopText {
            width: parent.width
            visible: root.episodeLabel.length > 0
            text: root.episodeLabel
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        DesktopText {
            width: parent.width
            visible: root.resumeText.length > 0
            text: root.resumeText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.activate();
        }
        onDoubleClicked: root.detailsRequested(root.item)
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate();
            event.accepted = true;
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 100
        radius: DesktopTheme.focus.ringOffset + DesktopTheme.radius.md
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }
}
