import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Square cover card of an album, artist, song, playlist or station. With `selectKind` a click shows the item in the
 * context panel, a double click plays the item of the menu, and the title or Return, Enter or Space activates the
 * card. Without it any click activates the card. Right-click opens the menu of `contextKind`.
 */
FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    property string subtitle2: ""
    property string artworkSource: ""
    /** Several covers in place of the one, as a `DesktopMosaic` shows them. */
    property var artworkSources: root.artworkSource.length > 0 ? [root.artworkSource] : []
    property string iconName: "music"
    property string badgeText: ""
    property string badgeVariant: "default"
    property bool dimmed: false
    property string contextKind: ""
    property var contextItem: ({})
    /** The item a click selects. `selectId` is the menu's item unless it is set. */
    property string selectKind: ""
    property string selectId: root.contextItem && root.contextItem.publicId ? String(root.contextItem.publicId) : ""
    /** Names the card on its page, to `DesktopPageScrollArea` and to the selection. */
    property string positionKey: root.selectId
    /** Marks the card, for what a card shows apart from the selection. */
    property bool marked: false
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property alias artwork: cover
    readonly property alias titleText: titleLabel
    readonly property alias subtitleText: subtitleLabel
    readonly property alias contextMenu: itemContextMenu
    /** For `DesktopCardGrid`. */
    readonly property bool busy: itemContextMenu.busy
    readonly property bool hovered: pointer.hovered
    readonly property alias selected: pointerArea.selected

    signal activated()

    implicitWidth: 168
    implicitHeight: width + 14 + titleLabel.implicitHeight + (subtitle.length > 0 ? subtitleLabel.implicitHeight + 2 : 0)
        + (subtitle2.length > 0 ? subtitle2Label.implicitHeight + 2 : 0)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.title, root.subtitle, root.subtitle2, root.badgeText].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected || root.marked
    Accessible.onPressAction: root.activate()

    function activate() {
        if (!root.enabled) return;
        root.activated();
    }

    HoverHandler { id: pointer }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -6
        radius: DesktopTheme.radius.lg
        color: root.hovered || root.selected || root.marked ? DesktopTheme.color.card : "transparent"

        DesktopSelectionMark {
            visible: root.selected || root.marked
            radius: parent.radius
        }

        DesktopFocusRing { control: root; inset: true; controlRadius: parent.radius }
    }

    MusicItemArea {
        id: pointerArea
        anchors.fill: parent
        kind: root.selectKind
        publicId: root.selectId
        place: root.positionKey
        own: root.selectKind === root.contextKind
        onActivated: root.activate()
        onPlayRequested: itemContextMenu.play(root.contextKind, root.contextItem)
        onMenuRequested: (x, y) => {
            if (root.contextKind.length > 0) itemContextMenu.openFor(x, y, root.contextKind, root.contextItem);
        }
    }

    DesktopMosaic {
        id: cover
        objectName: "musicCardArtwork"
        width: parent.width
        height: parent.width
        radius: DesktopTheme.radius.lg
        sources: root.artworkSources
        iconName: root.iconName
        iconSize: 34
        opacity: root.dimmed ? 0.55 : 1.0
    }

    Rectangle {
        anchors.top: cover.top
        anchors.right: cover.right
        anchors.margins: 8
        visible: root.badgeText.length > 0
        width: badge.implicitWidth
        height: badge.implicitHeight
        color: "transparent"

        DesktopBadge {
            id: badge
            text: root.badgeText
            variant: root.badgeVariant
        }
    }

    DesktopText {
        id: titleLabel
        anchors.top: cover.bottom
        anchors.topMargin: 8
        width: Math.min(implicitWidth, parent.width)
        text: root.title
        typeRole: DesktopTheme.text.bodySm
        fontWeight: 500
        font.underline: titlePointer.containsMouse
        color: root.dimmed ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground
        elide: Text.ElideRight

        MouseArea {
            id: titlePointer
            anchors.fill: parent
            enabled: pointerArea.selectable
            hoverEnabled: true
            cursorShape: Qt.PointingHandCursor
            onClicked: {
                root.forceActiveFocus();
                root.activate();
            }
        }
    }

    DesktopText {
        id: subtitleLabel
        anchors.top: titleLabel.bottom
        anchors.topMargin: 2
        width: parent.width
        visible: root.subtitle.length > 0
        text: root.subtitle
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        elide: Text.ElideRight
    }

    DesktopText {
        id: subtitle2Label
        anchors.top: subtitleLabel.visible ? subtitleLabel.bottom : titleLabel.bottom
        anchors.topMargin: 2
        width: parent.width
        visible: root.subtitle2.length > 0
        text: root.subtitle2
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        elide: Text.ElideRight
    }

    MusicItemMenu {
        id: itemContextMenu
        client: root.client
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: event => {
        if (DesktopKeys.presses(event)) root.activate();
        else if (DesktopKeys.opensMenu(event)) pointerArea.menuRequested(root.width / 2, root.width / 2);
        else return;
        event.accepted = true;
    }
}
