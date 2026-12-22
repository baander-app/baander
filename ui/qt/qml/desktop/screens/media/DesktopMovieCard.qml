import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie poster card: a click on the poster shows the movie in the context panel, and the title or
 * Return, Enter or Space opens it. Right-click and the More button open its action menu.
 */
FocusScope {
    id: root
    property var movie: ({})
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string collectionId: ""
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: root.movieId

    readonly property string movieId: root.movie && root.movie.publicId ? String(root.movie.publicId) : ""
    readonly property string movieTitle: root.movie && root.movie.title ? String(root.movie.title) : "Untitled"
    readonly property bool isWatched: videoMenu.isWatched
    readonly property bool selected: DesktopSelection.shows("movie", root.movieId)
    readonly property color cardColor: DesktopTheme.color.card
    readonly property real progressFraction: {
        const value = Number(root.movie && root.movie.progress);
        return isFinite(value) ? Math.max(0, Math.min(1, value)) : 0;
    }
    readonly property string metaText: root.buildMeta()
    readonly property real posterHeight: Math.round(root.width * 3 / 2)

    readonly property alias poster: posterArt
    readonly property alias titleText: titleLabel
    readonly property alias menuButton: menuButtonItem
    readonly property alias menu: videoMenu

    signal changed()
    signal openRequested()
    signal addToCollectionRequested(var movie)

    width: 168
    implicitHeight: root.posterHeight + 8 + captionRow.height
    height: implicitHeight
    activeFocusOnTab: true

    function buildMeta() {
        const parts = [];
        if (root.movie && root.movie.year !== undefined && root.movie.year !== null) parts.push(String(root.movie.year));
        if (root.movie && typeof root.movie.rating === "number") parts.push(root.movie.rating.toFixed(1));
        return parts.join(" · ");
    }

    function openDetail() { videoMenu.openDetails(); }

    function activate() { root.openDetail(); }

    function preview() {
        root.forceActiveFocus();
        DesktopSelection.select("movie", root.movieId);
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: function(mouse) {
            root.forceActiveFocus();
            videoMenu.openAt(root, mouse.x, mouse.y);
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            if (!root.activeFocus) return;
            root.openDetail();
            event.accepted = true;
        }
    }

    Rectangle {
        id: cardSurface
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: root.cardColor
        clip: true

        Rectangle {
            id: posterBox
            width: parent.width
            height: root.posterHeight
            color: DesktopTheme.color.muted

            DesktopArtwork {
                id: posterArt
                anchors.fill: parent
                source: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
                iconName: "movies"
                iconSize: 30
            }

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.bottom: parent.bottom
                height: 4
                visible: root.progressFraction > 0
                color: DesktopTheme.color.muted

                Rectangle {
                    width: parent.width * root.progressFraction
                    height: parent.height
                    color: DesktopTheme.color.primary
                }
            }

            DesktopBadge {
                anchors.left: parent.left
                anchors.top: parent.top
                anchors.margins: 8
                text: "Watched"
                variant: "success"
                visible: root.isWatched
            }

            MouseArea {
                anchors.fill: parent
                cursorShape: Qt.PointingHandCursor
                onClicked: root.preview()
            }
        }

        Item {
            id: captionRow
            x: 8
            y: posterBox.height + 4
            width: parent.width - 16
            height: Math.max(captionColumn.implicitHeight, menuButtonItem.height)

            Column {
                id: captionColumn
                width: parent.width - menuButtonItem.width - 4
                spacing: 2

                DesktopText {
                    id: titleLabel
                    objectName: "movieCardTitle"
                    width: Math.min(implicitWidth, parent.width)
                    text: root.movieTitle
                    typeRole: DesktopTheme.text.bodySm
                    fontWeight: 500
                    font.underline: titlePointer.containsMouse
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight

                    MouseArea {
                        id: titlePointer
                        anchors.fill: parent
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onClicked: {
                            root.forceActiveFocus();
                            root.openDetail();
                        }
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: text.length > 0
                    text: root.metaText
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
            }

            DesktopIconButton {
                id: menuButtonItem
                objectName: "movieCardMenu"
                anchors.right: parent.right
                anchors.top: parent.top
                iconName: "more"
                tooltip: "Options for " + root.movieTitle
                size: "iconXs"
                variant: "ghost"
                enabled: !videoMenu.busy
                onClicked: videoMenu.openAt(root, -menuButtonItem.width, root.height - 28)
            }
        }

        DesktopSelectionMark {
            visible: root.selected
            radius: cardSurface.radius
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 1000
        radius: DesktopTheme.radius.lg + DesktopTheme.focus.ringOffset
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
        item: root.movie
        collectionId: root.collectionId
        onChanged: root.changed()
        onDetailsOpened: root.openRequested()
        onAddToCollectionRequested: function(movie) { root.addToCollectionRequested(movie); }
    }
}
