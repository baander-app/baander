import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Song row with a selectable number, artwork, title/subtitle, duration and conditional
 * actions (favorite, details, add to playlist, remove and playlist reorder controls).
 */
FocusScope {
    id: root
    property string numberText: ""
    property string title: ""
    property string subtitle: ""
    property string songId: ""
    property string artworkSource: ""
    property string durationText: ""
    property string badgeText: ""
    property bool available: true
    property bool loved: false
    property bool showLove: false
    property bool showDetails: false
    property bool showAdd: false
    property bool showRemove: false
    property bool showMoveUp: false
    property bool showMoveDown: false
    property bool canMoveUp: true
    property bool canMoveDown: true
    property bool selected: false
    property var songData: ({})
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property var contextItem: root.songData && Object.keys(root.songData).length > 0
        ? root.songData
        : ({ publicId: root.songId, title: root.title, available: root.available })

    readonly property alias loveButton: loveButton
    readonly property alias detailsButton: detailsButton
    readonly property alias addButton: addButton
    readonly property alias removeButton: removeButton
    readonly property alias moveUpButton: moveUpButton
    readonly property alias moveDownButton: moveDownButton
    readonly property alias activateArea: activateMouse
    readonly property alias contextMenu: itemContextMenu

    signal activated()
    signal lovedToggled()
    signal detailsRequested()
    signal addRequested()
    signal removeRequested()
    signal moveUpRequested()
    signal moveDownRequested()

    implicitHeight: 52
    activeFocusOnTab: true

    function activate() {
        if (!root.enabled) return;
        root.forceActiveFocus();
        root.activated();
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.selected ? DesktopTheme.color.highlight
            : (activateMouse.containsMouse ? DesktopTheme.color.secondary : "transparent")
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
    }

    Row {
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 6
        spacing: 10

        DesktopText {
            visible: root.numberText.length > 0
            width: 30
            height: parent.height
            text: root.numberText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            horizontalAlignment: Text.AlignRight
            verticalAlignment: Text.AlignVCenter
        }

        DesktopArtwork {
            id: artwork
            anchors.verticalCenter: parent.verticalCenter
            width: 36
            height: 36
            radius: DesktopTheme.radius.sm
            source: root.artworkSource
            iconName: "music"
            iconSize: 16
            opacity: root.available ? 1.0 : 0.55
        }

        Item {
            id: activateArea
            width: Math.max(0, parent.width - (root.numberText.length > 0 ? 40 : 10)
                - (artwork.visible ? artwork.width + parent.spacing : 0)
                - (durationLabel.visible ? durationLabel.width : 0)
                - actionRow.width - parent.spacing * 3)
            height: parent.height

            MouseArea {
                id: activateMouse
                anchors.fill: parent
                hoverEnabled: true
                cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
                onClicked: root.activate()
                // Without a handler the second press of a double click counts as another click.
                onDoubleClicked: {}
            }

            Column {
                anchors.verticalCenter: parent.verticalCenter
                anchors.left: parent.left
                anchors.right: parent.right
                spacing: 2

                Row {
                    width: parent.width
                    spacing: 6

                    DesktopText {
                        width: Math.max(0, Math.min(implicitWidth, parent.width - badgeSlot.width - 6))
                        text: root.title
                        typeRole: DesktopTheme.text.bodySm
                        fontWeight: 500
                        color: root.available ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    Item {
                        id: badgeSlot
                        width: root.badgeText.length > 0 ? unavailableBadge.implicitWidth : 0
                        height: 18

                        DesktopBadge {
                            id: unavailableBadge
                            visible: root.badgeText.length > 0
                            text: root.badgeText
                            variant: "outline"
                        }
                    }
                }

                DesktopText {
                    visible: root.subtitle.length > 0
                    width: parent.width
                    text: root.subtitle
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
            }
        }

        DesktopText {
            id: durationLabel
            visible: root.durationText.length > 0
            anchors.verticalCenter: parent.verticalCenter
            width: 48
            text: root.durationText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            horizontalAlignment: Text.AlignRight
        }

        Row {
            id: actionRow
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopIconButton {
                id: moveUpButton
                visible: root.showMoveUp
                enabled: root.canMoveUp
                iconName: "chevron-up"
                tooltip: "Move up"
                size: "iconXs"
                variant: "ghost"
                onClicked: root.moveUpRequested()
            }

            DesktopIconButton {
                id: moveDownButton
                visible: root.showMoveDown
                enabled: root.canMoveDown
                iconName: "chevron-down"
                tooltip: "Move down"
                size: "iconXs"
                variant: "ghost"
                onClicked: root.moveDownRequested()
            }

            DesktopIconButton {
                id: loveButton
                visible: root.showLove
                iconName: "star"
                tooltip: root.loved ? "Remove from Favorites" : "Add to Favorites"
                size: "iconXs"
                variant: root.loved ? "primary" : "ghost"
                onClicked: root.lovedToggled()
            }

            DesktopIconButton {
                id: addButton
                visible: root.showAdd
                enabled: root.available
                iconName: "playlists"
                tooltip: "Add to playlist"
                size: "iconXs"
                variant: "ghost"
                onClicked: root.addRequested()
            }

            DesktopIconButton {
                id: detailsButton
                visible: root.showDetails
                iconName: "details"
                tooltip: "Details"
                size: "iconXs"
                variant: "ghost"
                onClicked: root.detailsRequested()
            }

            DesktopIconButton {
                id: removeButton
                visible: root.showRemove
                iconName: "trash"
                tooltip: "Remove from playlist"
                size: "iconXs"
                variant: "ghost"
                onClicked: root.removeRequested()
            }
        }
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        z: 200
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            root.contextMenu.openFor(mouse.x, mouse.y, "song", root.contextItem);
            mouse.accepted = true;
        }
    }

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicTrackContextMenu"
        contextItem: root.contextItem
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate();
            event.accepted = true;
        }
    }
}
