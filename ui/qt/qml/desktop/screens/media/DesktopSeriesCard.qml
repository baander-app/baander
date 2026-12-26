import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Series poster card for the TV home/browse grid. A right click or the Menu key copies its title. */
FocusScope {
    id: root
    property var series: ({})
    property var router: null
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: root.seriesId

    readonly property string seriesId: root.series && root.series.publicId ? String(root.series.publicId) : ""
    readonly property string seriesName: root.series && root.series.name ? String(root.series.name) : "Untitled"
    readonly property string metaText: String(root.series && root.series.episodeCountText || "")

    readonly property alias poster: posterArt
    readonly property alias titleText: nameLabel

    signal openRequested()

    width: 168
    implicitHeight: cardColumn.implicitHeight + 16
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.seriesName, root.metaText].filter(part => part.length > 0).join(", ")
    Accessible.onPressAction: root.activate()

    function openDetail() {
        if (root.seriesId.length === 0) return;
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/tv/series/" + encodeURIComponent(root.seriesId));
        }
        root.openRequested();
    }

    function activate() { root.openDetail(); }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onPressed: mouse => {
            root.forceActiveFocus();
            if (mouse.button === Qt.RightButton) copyMenu.openAt(root, mouse.x, mouse.y);
        }
        onClicked: mouse => { if (mouse.button === Qt.LeftButton) root.openDetail(); }
    }

    Keys.onPressed: event => {
        if (DesktopKeys.activates(event)) root.openDetail();
        else if (DesktopKeys.opensMenu(event)) copyMenu.openAt(root, root.width / 2, root.width / 2);
        else return;
        event.accepted = true;
    }

    DesktopCopyMenu {
        id: copyMenu
        text: root.seriesName
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.color: DesktopTheme.color.border
        border.width: 1
    }

    Column {
        id: cardColumn
        x: 8
        y: 8
        width: root.width - 16
        spacing: 6

        Rectangle {
            width: parent.width
            height: 252
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.muted
            clip: true

            DesktopArtwork {
                id: posterArt
                anchors.fill: parent
                source: root.series && root.series.posterUrl ? String(root.series.posterUrl) : ""
                iconName: "tv"
                iconSize: 30
            }
        }

        DesktopText {
            id: nameLabel
            width: parent.width
            text: root.seriesName
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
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

    DesktopFocusRing { controlRadius: DesktopTheme.radius.lg }
}
