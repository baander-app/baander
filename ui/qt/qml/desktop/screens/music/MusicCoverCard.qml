import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Square cover card used by the home rows, album and artist grids and recommendation rows. */
FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    property string subtitle2: ""
    property string artworkSource: ""
    property string iconName: "music"
    property string badgeText: ""
    property string badgeVariant: "default"
    property bool dimmed: false
    property string contextKind: ""
    property var contextItem: ({})
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property alias artwork: cover
    readonly property alias titleText: titleLabel
    readonly property alias subtitleText: subtitleLabel
    readonly property alias contextMenu: itemContextMenu
    readonly property bool hovered: mouse.containsMouse

    signal activated()
    signal playRequested()

    implicitWidth: 168
    implicitHeight: width + 14 + titleLabel.implicitHeight + (subtitle.length > 0 ? subtitleLabel.implicitHeight + 2 : 0)
        + (subtitle2.length > 0 ? subtitle2Label.implicitHeight + 2 : 0)
    activeFocusOnTab: true

    function activate() {
        if (!root.enabled) return;
        root.activated();
    }

    Rectangle {
        id: cardBackground
        anchors.fill: parent
        anchors.margins: -6
        radius: DesktopTheme.radius.lg
        color: root.hovered ? DesktopTheme.color.card : "transparent"
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
    }

    DesktopArtwork {
        id: cover
        objectName: "musicCardArtwork"
        width: parent.width
        height: parent.width
        radius: DesktopTheme.radius.lg
        source: root.artworkSource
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
        width: parent.width
        text: root.title
        typeRole: DesktopTheme.text.bodySm
        fontWeight: 500
        color: root.dimmed ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground
        elide: Text.ElideRight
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

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: {
            root.forceActiveFocus();
            root.activate();
        }
        onDoubleClicked: root.playRequested()
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        z: 200
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            if (root.contextKind.length === 0) return;
            root.contextMenu.openFor(mouse.x, mouse.y, root.contextKind, root.contextItem);
            mouse.accepted = true;
        }
    }

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicCardContextMenu"
        contextItem: root.contextItem
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
        artworkUrl: root.artworkSource
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate();
            event.accepted = true;
        }
    }
}
