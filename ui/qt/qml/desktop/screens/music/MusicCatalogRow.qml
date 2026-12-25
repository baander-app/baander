import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * List row of an album or artist: a click selects it, a double click plays it, and the title or Return, Enter or
 * Space opens its page. Right-click opens its menu.
 */
FocusScope {
    id: root
    /** `album` or `artist`. */
    property string kind: "album"
    property var item: ({})
    property string trailingText: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    /** Names the row to `DesktopPageScrollArea`. */
    property string positionKey: facts.publicId

    readonly property alias titleText: titleLabel
    readonly property alias contextMenu: itemContextMenu
    readonly property alias selected: pointerArea.selected

    implicitWidth: 240
    implicitHeight: DesktopTheme.scaled(48)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [facts.title, facts.subtitle, root.trailingText].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: facts.open()

    MusicCatalogItem {
        id: facts
        kind: root.kind
        item: root.item
        router: root.router
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.selected ? DesktopTheme.color.highlight : (pointer.hovered ? DesktopTheme.color.secondary : "transparent")
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
    }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: pointerArea
        anchors.fill: parent
        kind: root.kind
        publicId: facts.publicId
        onPlayRequested: itemContextMenu.play(root.kind, root.item)
        onMenuRequested: (x, y) => itemContextMenu.openFor(x, y, root.kind, root.item)
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.md
    }

    DesktopArtwork {
        id: cover
        x: 10
        anchors.verticalCenter: parent.verticalCenter
        width: 36
        height: 36
        radius: DesktopTheme.radius.sm
        source: facts.artworkUrl
        iconName: facts.iconName
        iconSize: 16
    }

    Column {
        anchors.left: cover.right
        anchors.leftMargin: 12
        anchors.right: trailing.left
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter
        spacing: 2

        DesktopText {
            id: titleLabel
            width: Math.min(implicitWidth, parent.width)
            text: facts.title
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
                    facts.open();
                }
            }
        }

        DesktopText {
            width: parent.width
            visible: text.length > 0
            text: facts.subtitle
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }

    DesktopText {
        id: trailing
        anchors.right: parent.right
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter
        text: root.trailingText
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }

    Keys.onPressed: event => {
        if (DesktopKeys.activates(event)) facts.open();
        else if (DesktopKeys.opensMenu(event)) pointerArea.menuRequested(root.width / 2, root.height);
        else return;
        event.accepted = true;
    }

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicCatalogRowMenu"
        contextItem: root.item
        client: root.client
        controller: root.controller
        router: root.router
        auth: root.auth
    }
}
