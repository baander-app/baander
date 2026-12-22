import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Series poster card for the TV home/browse grid. */
FocusScope {
    id: root
    property var series: ({})
    property var router: null
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: root.seriesId

    readonly property string seriesId: root.series && root.series.publicId ? String(root.series.publicId) : ""
    readonly property string seriesName: root.series && root.series.name ? String(root.series.name) : "Untitled"
    readonly property string metaText: root.buildMeta()

    readonly property alias poster: posterArt
    readonly property alias titleText: nameLabel

    signal openRequested()

    width: 168
    implicitHeight: cardColumn.implicitHeight + 16
    height: implicitHeight
    activeFocusOnTab: true

    function buildMeta() {
        const seasons = root.series && root.series.seasons ? root.series.seasons : [];
        let owned = 0;
        for (let i = 0; i < seasons.length; ++i) {
            const season = seasons[i];
            if (season) owned += Number(season.ownedCount) || 0;
        }
        owned += Number(root.series && root.series.unseasonedCount) || 0;
        return owned > 0 ? owned + (owned === 1 ? " episode" : " episodes") : "";
    }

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
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus();
            root.openDetail();
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.openDetail();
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

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 100
        radius: DesktopTheme.radius.lg + DesktopTheme.focus.ringOffset
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }
}
