import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Continue-watching/up-next card for a movie or episode viewing item, matching the web
 * ViewingRows card: the whole card plays the item, with artwork above its labels and the title's
 * action menu on right-click and the More button.
 */
FocusScope {
    id: root
    property var item: ({})
    property bool resume: true
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: videoMenu.titleId

    readonly property string title: root.item && root.item.title ? String(root.item.title) : "Untitled"
    readonly property string seriesTitle: root.item && root.item.seriesTitle ? String(root.item.seriesTitle) : ""
    readonly property string posterUrl: root.item && root.item.posterUrl ? String(root.item.posterUrl) : ""
    readonly property string episodeLabel: root.buildEpisodeLabel()
    readonly property string resumeText: root.buildResumeText()
    readonly property bool isMovie: root.item && String(root.item.titleKind) === "movie"
    readonly property bool hovered: pointer.containsMouse

    readonly property alias poster: posterArt
    readonly property alias titleText: titleLabel
    readonly property alias menu: videoMenu
    readonly property alias menuButton: menuButtonItem

    signal changed()
    signal addToCollectionRequested(var movie)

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

    function activate() { videoMenu.play(); }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.hovered ? DesktopTheme.color.muted : "transparent"
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        cursorShape: Qt.PointingHandCursor
        onPressed: function(mouse) {
            root.forceActiveFocus();
            if (mouse.button === Qt.RightButton) videoMenu.openAt(root, mouse.x, mouse.y);
        }
        onClicked: function(mouse) { if (mouse.button === Qt.LeftButton) root.activate(); }
        onDoubleClicked: function(mouse) { if (mouse.button === Qt.LeftButton) videoMenu.openDetails(); }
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

        Column {
            width: parent.width
            spacing: 4

            Item {
                width: parent.width
                height: Math.max(captionColumn.implicitHeight, menuButtonItem.height)

                Column {
                    id: captionColumn
                    width: parent.width - menuButtonItem.width - 4
                    spacing: 4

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
                }

                DesktopIconButton {
                    id: menuButtonItem
                    objectName: "viewingCardMenu"
                    anchors.right: parent.right
                    iconName: "more"
                    tooltip: "Options for " + root.title
                    size: "iconXs"
                    variant: "ghost"
                    enabled: !videoMenu.busy
                    onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
                }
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
                objectName: "viewingCardResume"
                width: parent.width
                visible: root.resumeText.length > 0
                text: root.resumeText
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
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
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 100
        radius: DesktopTheme.focus.ringOffset + DesktopTheme.radius.md
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }

    DesktopVideoMenu {
        id: videoMenu
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
        kind: root.isMovie ? "movie" : "episode"
        item: root.item
        onChanged: root.changed()
        onAddToCollectionRequested: function(movie) { root.addToCollectionRequested(movie); }
    }
}
