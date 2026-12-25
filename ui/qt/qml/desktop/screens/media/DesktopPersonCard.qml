import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Person/director portrait card linking to the person or director detail route. */
FocusScope {
    id: root
    property var person: ({})
    property var router: null
    property string routePrefix: "/people/"
    property string subtitle: ""
    /** Names the card to `DesktopPageScrollArea`. */
    property string positionKey: root.personId

    readonly property string personId: root.person && root.person.publicId ? String(root.person.publicId) : ""
    readonly property string personName: root.person && root.person.name ? String(root.person.name) : "Unknown"
    readonly property string profileUrl: root.person && root.person.profileUrl ? String(root.person.profileUrl) : ""
    readonly property string detailText: root.subtitle.length > 0 ? root.subtitle : String(root.person && root.person.countText || "")

    readonly property alias portrait: portraitArt
    readonly property alias nameText: nameLabel
    readonly property alias countText: countLabel

    signal openRequested()

    width: 152
    implicitHeight: cardColumn.implicitHeight + 20
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.personName, root.detailText].filter(part => part.length > 0).join(", ")
    Accessible.onPressAction: root.activate()

    function openDetail() {
        if (root.personId.length === 0) return;
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate(root.routePrefix + encodeURIComponent(root.personId));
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

    Keys.onPressed: event => {
        if (!DesktopKeys.activates(event)) return;
        root.openDetail();
        event.accepted = true;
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
        x: 10
        y: 10
        width: root.width - 20
        spacing: 6

        Rectangle {
            width: parent.width
            height: 198
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.muted
            clip: true

            DesktopArtwork {
                id: portraitArt
                anchors.fill: parent
                source: root.profileUrl
                iconName: "artists"
                iconSize: 32
            }
        }

        DesktopText {
            id: nameLabel
            width: parent.width
            text: root.personName
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            color: DesktopTheme.color.foreground
            wrapMode: Text.WordWrap
            maximumLineCount: 2
            elide: Text.ElideRight
        }

        DesktopText {
            id: countLabel
            width: parent.width
            visible: text.length > 0
            text: root.detailText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }

    DesktopFocusRing { controlRadius: DesktopTheme.radius.lg }
}
