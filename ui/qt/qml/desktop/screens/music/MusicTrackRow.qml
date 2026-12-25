import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Song row with a number, artwork, title and subtitle, duration and conditional actions (favorite, details, add to
 * playlist, remove and playlist reorder controls). Return, Enter or Space activates it. With `selects` a click shows
 * the song in the context panel and a double click activates the row; without it a click activates the row.
 */
FocusScope {
    id: root
    property string numberText: ""
    property string title: ""
    property string subtitle: ""
    property string songId: ""
    property string artworkSource: ""
    property string durationText: ""
    /** A note before the duration, such as the number of plays. */
    property string detailText: ""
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
    property bool selects: false
    /** Names the row to `DesktopPageScrollArea`. */
    property string positionKey: String(root.contextItem.publicId || "")
    property var songData: ({})
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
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
    readonly property alias playButton: indexCell.playButton
    readonly property bool playing: itemContextMenu.player.isCurrent(String(root.contextItem.publicId || ""))
    readonly property bool selected: DesktopSelection.shows("song", String(root.contextItem.publicId || ""))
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

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.title, root.subtitle, root.playing ? "Playing" : "", root.badgeText, root.detailText, root.durationText].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: root.activate()

    function activate() {
        if (!root.enabled) return;
        root.forceActiveFocus();
        root.activated();
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.playing ? Qt.alpha(DesktopTheme.color.primary, 0.1)
            : (root.selected ? DesktopTheme.color.highlight
                : (pointer.hovered ? DesktopTheme.color.secondary : "transparent"))
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
    }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: activateMouse
        anchors.fill: parent
        kind: root.selects ? "song" : ""
        publicId: String(root.contextItem.publicId || "")
        onActivated: root.activate()
        onPlayRequested: root.activate()
        onMenuRequested: (x, y) => itemContextMenu.openFor(x, y, "song", root.contextItem)
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.md
    }

    Row {
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 6
        spacing: 10

        MusicSongIndex {
            id: indexCell
            visible: root.numberText.length > 0
            width: 30
            height: parent.height
            number: root.numberText
            songTitle: root.title
            available: root.available
            playing: root.playing
            pointed: pointer.hovered
            onPlayRequested: root.activate()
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
            width: Math.max(0, parent.width - (root.numberText.length > 0 ? 40 : 10)
                - (artwork.visible ? artwork.width + parent.spacing : 0)
                - (detailLabel.visible ? detailLabel.width + parent.spacing : 0)
                - (durationLabel.visible ? durationLabel.width : 0)
                - actionRow.width - parent.spacing * 3)
            height: parent.height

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
                        color: root.playing ? DesktopTheme.color.accentText
                            : (root.available ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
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
            id: detailLabel
            visible: root.detailText.length > 0
            anchors.verticalCenter: parent.verticalCenter
            text: root.detailText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            id: durationLabel
            visible: root.durationText.length > 0
            anchors.verticalCenter: parent.verticalCenter
            width: Math.max(48, implicitWidth)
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

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicTrackContextMenu"
        contextItem: root.contextItem
        client: root.client
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: event => {
        if (DesktopKeys.activates(event)) root.activate();
        else if (DesktopKeys.opensMenu(event)) activateMouse.menuRequested(root.width / 2, root.height);
        else return;
        event.accepted = true;
    }
}
