import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Song row with a number, artwork, title and subtitle, duration and the controls of the list it is in: favorite, and
 * remove and reorder for a playlist. Every other action is in its menu. A click selects the song and shows it in the
 * context panel; a double click, Return, Enter or Space activates the row. `compact` leaves the artwork out, for a list
 * of songs with one cover.
 */
FocusScope {
    id: root
    property string numberText: ""
    property string title: ""
    property string subtitle: ""
    property string songId: ""
    property string artworkSource: String(root.contextItem.artworkUrl || "")
    property string durationText: ""
    /** A note before the duration, such as the number of plays. */
    property string detailText: ""
    property string badgeText: ""
    property bool available: true
    property bool loved: false
    property bool showLove: false
    property bool showRemove: false
    property bool showMoveUp: false
    property bool showMoveDown: false
    property bool canMoveUp: true
    property bool canMoveDown: true
    property bool compact: false
    /** The `MusicSongSelection` of the list. */
    property var selection: null
    /** Names the row in it. */
    property string rowKey: String(root.contextItem.publicId || "")
    readonly property alias marked: activateMouse.marked
    /** Secondary text, which is stronger on the fill of a selected row. */
    readonly property color quietColor: root.marked ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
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

    readonly property Item loveButton: loveButtonMaker.count > 0 ? loveButtonMaker.itemAt(0) : null
    readonly property Item removeButton: removeButtonMaker.count > 0 ? removeButtonMaker.itemAt(0) : null
    readonly property Item moveUpButton: moveUpButtonMaker.count > 0 ? moveUpButtonMaker.itemAt(0) : null
    readonly property Item moveDownButton: moveDownButtonMaker.count > 0 ? moveDownButtonMaker.itemAt(0) : null
    readonly property alias activateArea: activateMouse
    readonly property alias playButton: indexCell.playButton
    readonly property bool playing: player.isCurrent(String(root.contextItem.publicId || ""))
    readonly property bool selected: DesktopSelection.shows("song", String(root.contextItem.publicId || ""))
    readonly property alias contextMenu: itemContextMenu

    signal activated()
    signal lovedToggled()
    signal removeRequested()
    signal moveUpRequested()
    signal moveDownRequested()

    implicitHeight: DesktopTheme.scaled(root.compact ? (root.subtitle.length > 0 ? 48 : 32) : 52)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.title, root.subtitle, root.playing ? "Playing" : "", root.badgeText, root.detailText, root.durationText].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selection !== null ? root.marked : root.selected
    Accessible.onPressAction: root.activate()

    function activate() {
        if (!root.enabled) return;
        root.forceActiveFocus();
        root.activated();
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.marked ? DesktopTheme.color.selected : root.playing ? Qt.alpha(DesktopTheme.color.primary, 0.1)
            : (root.selected ? DesktopTheme.color.highlight
                : (pointer.hovered ? DesktopTheme.color.secondary : "transparent"))
    }

    DesktopFocusRing { inset: true; controlRadius: DesktopTheme.radius.md }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: activateMouse
        anchors.fill: parent
        kind: "song"
        selection: root.selection
        rowKey: root.rowKey
        publicId: String(root.contextItem.publicId || "")
        onActivated: root.activate()
        onPlayRequested: root.activate()
        onMenuRequested: (x, y) => itemContextMenu.openForRow(x, y, root.contextItem, activateMouse)
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.md
    }

    Row {
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8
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
            marked: root.marked
            pointed: pointer.hovered
            onPlayRequested: root.activate()
        }

        DesktopArtwork {
            id: artwork
            visible: !root.compact
            anchors.verticalCenter: parent.verticalCenter
            width: 36
            height: 36
            radius: DesktopTheme.radius.sm
            source: root.artworkSource
            iconName: "music"
            iconSize: 16
            opacity: root.available ? 1.0 : 0.55

            // A row without a number shows here that it is selected.
            Rectangle {
                objectName: "musicArtworkMark"
                visible: root.marked && !indexCell.visible
                anchors.fill: parent
                radius: artwork.radius
                color: Qt.alpha(DesktopTheme.color.primary, 0.85)

                DesktopIcon {
                    anchors.centerIn: parent
                    name: "check"
                    size: 18
                    color: DesktopTheme.color.primaryForeground
                }
            }
        }

        Item {
            // What the others leave.
            width: Math.max(0, [indexCell, artwork, detailLabel, actionRow, durationLabel].reduce((left, item) =>
                item.visible && item.width > 0 ? left - item.width - parent.spacing : left, parent.width))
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
                    color: root.quietColor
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
            color: root.quietColor
        }

        Row {
            id: actionRow
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            // Each button exists only where it is shown. A Loader would be a focus scope between the row and its button.
            Item {
                id: edits
                /** On every row they would be louder than the songs. */
                readonly property bool shown: pointer.hovered || root.activeFocus
                width: editRow.width
                height: editRow.height

                Row {
                    id: editRow
                    spacing: 2
                    opacity: edits.shown ? 1 : 0

                    Repeater {
                        id: moveUpButtonMaker
                        model: root.showMoveUp ? 1 : 0
                        DesktopIconButton {
                            enabled: root.canMoveUp
                            iconName: "chevron-up"
                            tooltip: "Move up"
                            size: "iconXs"
                            variant: "ghost"
                            onClicked: root.moveUpRequested()
                        }
                    }

                    Repeater {
                        id: moveDownButtonMaker
                        model: root.showMoveDown ? 1 : 0
                        DesktopIconButton {
                            enabled: root.canMoveDown
                            iconName: "chevron-down"
                            tooltip: "Move down"
                            size: "iconXs"
                            variant: "ghost"
                            onClicked: root.moveDownRequested()
                        }
                    }

                    Repeater {
                        id: removeButtonMaker
                        model: root.showRemove ? 1 : 0
                        DesktopIconButton {
                            iconName: "trash"
                            tooltip: "Remove from playlist"
                            size: "iconXs"
                            variant: "ghost"
                            onClicked: root.removeRequested()
                        }
                    }
                }

                // A finger can touch the buttons before they show. It means the row then, and so does the second of two
                // quick taps.
                MouseArea {
                    anchors.fill: parent
                    objectName: "musicUnseenButtons"
                    visible: !edits.shown || secondTap.running
                    onPressed: {
                        secondTap.restart();
                        root.forceActiveFocus();
                    }
                    onClicked: mouse => activateMouse.click(mouse.modifiers)
                    onDoubleClicked: mouse => activateMouse.doubleClicked(mouse)

                    Timer {
                        id: secondTap
                        interval: Application.styleHints.mouseDoubleClickInterval
                    }
                }
            }

            Repeater {
                id: loveButtonMaker
                model: root.showLove ? 1 : 0
                DesktopIconButton {
                    iconName: "star"
                    tooltip: root.loved ? "Remove from Favorites" : "Add to Favorites"
                    size: "iconXs"
                    variant: root.loved ? "primary" : "ghost"
                    onClicked: root.lovedToggled()
                }
            }
        }

        DesktopText {
            id: durationLabel
            visible: root.durationText.length > 0
            anchors.verticalCenter: parent.verticalCenter
            width: Math.max(48, implicitWidth)
            text: root.durationText
            typeRole: DesktopTheme.text.caption
            color: root.quietColor
            horizontalAlignment: Text.AlignRight
        }
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    MusicItemMenu {
        id: itemContextMenu
        client: root.client
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: event => {
        if (root.selection !== null && root.selection.takesKey(event, root.rowKey)) return;
        if (DesktopKeys.presses(event)) root.activate();
        else if (DesktopKeys.opensMenu(event)) activateMouse.menuRequested(root.width / 2, root.height);
        else return;
        event.accepted = true;
    }
}
