import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One song row of the column browser song table, matching the web VirtualSongRow:
 * a 32 px table line with index/play affordance, title, artist, album and duration.
 */
FocusScope {
    id: root
    property var song: ({})
    property int songIndex: 0
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property alias contextMenu: itemContextMenu
    readonly property alias rowMouse: rowMouse
    readonly property bool playing: player.isCurrent(String(root.song.publicId || ""))
    readonly property bool available: root.song ? root.song.available !== false : false
    readonly property string title: root.song && root.song.title ? String(root.song.title) : "Unknown"

    /** The `MusicSongSelection` of the list. */
    property var selection: null
    readonly property alias marked: rowMouse.marked
    /** Secondary text, which is stronger on the fill of a selected row. */
    readonly property color quietColor: root.marked ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground

    signal playRequested()

    implicitHeight: DesktopTheme.scaled(32)

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.title, root.playing ? "Playing" : "", root.available ? "" : "Unavailable", root.song.artistName,
                      root.song.albumName, root.song.lengthText].filter(part => part).join(", ")
    Accessible.focusable: true
    Accessible.selectable: true
    Accessible.selected: root.selection !== null ? root.marked : rowMouse.selected
    Accessible.onPressAction: root.playRequested()

    Keys.onPressed: event => {
        if (root.selection !== null && root.selection.takesKey(event, String(root.song.publicId || ""))) return;
        if (DesktopKeys.presses(event)) root.playRequested();
        else if (DesktopKeys.opensMenu(event)) rowMouse.menuRequested(root.width / 2, root.height);
        else return;
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        color: root.marked ? DesktopTheme.color.selected : root.playing
            ? Qt.rgba(DesktopTheme.color.primary.r, DesktopTheme.color.primary.g,
                      DesktopTheme.color.primary.b, 0.1)
            : (root.activeFocus || pointer.hovered ? DesktopTheme.color.highlight : "transparent")
    }

    DesktopFocusRing { inset: true; controlRadius: 0 }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: rowMouse
        anchors.fill: parent
        kind: "song"
        publicId: String(root.song.publicId || "")
        selection: root.selection
        onPlayRequested: root.playRequested()
        onMenuRequested: (x, y) => itemContextMenu.openForRow(x, y, root.song, rowMouse)
    }

    DesktopSelectionMark { visible: rowMouse.selected }

    Row {
        id: row
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8

        MusicSongIndex {
            width: 40
            height: row.height
            number: String(root.songIndex + 1)
            songTitle: root.title
            available: root.available
            playing: root.playing
            marked: root.marked
            pointed: pointer.hovered
            onPlayRequested: root.playRequested()
        }

        DesktopText {
            width: root.titleWidth
            height: row.height
            text: root.title + (root.available ? "" : " \u00B7 Unavailable")
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            color: root.playing ? (root.marked ? DesktopTheme.color.stateAccentText : DesktopTheme.color.accentText)
                : (root.available ? DesktopTheme.color.foreground : root.quietColor)
            leftPadding: 8
            rightPadding: 8
            elide: Text.ElideRight
            verticalAlignment: Text.AlignVCenter
        }

        DesktopText {
            width: quarterWidth
            height: row.height
            text: root.song && root.song.artistName ? String(root.song.artistName) : ""
            typeRole: DesktopTheme.text.bodySm
            color: root.quietColor
            leftPadding: 8
            rightPadding: 8
            elide: Text.ElideRight
            verticalAlignment: Text.AlignVCenter
        }

        DesktopText {
            width: quarterWidth
            height: row.height
            text: root.song && root.song.albumName ? String(root.song.albumName) : ""
            typeRole: DesktopTheme.text.bodySm
            color: root.quietColor
            leftPadding: 8
            rightPadding: 8
            elide: Text.ElideRight
            verticalAlignment: Text.AlignVCenter
        }

        DesktopText {
            width: DesktopTheme.scaled(64)
            height: row.height
            text: root.song && root.song.lengthText ? root.song.lengthText : "\u2014"
            typeRole: DesktopTheme.text.monoSm
            color: root.quietColor
            horizontalAlignment: Text.AlignRight
            verticalAlignment: Text.AlignVCenter
        }
    }

    readonly property real quarterWidth: Math.max(0,
        Math.min(Math.round(row.width * 0.25), Math.floor(Math.max(0, row.width - 40 - DesktopTheme.scaled(64)) / 2)))
    readonly property real titleWidth: Math.max(0, row.width - 40 - DesktopTheme.scaled(64) - quarterWidth * 2)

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
}
