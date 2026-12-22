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
    property bool focusedRow: false
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property alias contextMenu: itemContextMenu
    readonly property alias rowMouse: rowMouse
    readonly property bool playing: itemContextMenu.player.isCurrent(String(root.song.publicId || ""))
    readonly property bool available: root.song ? root.song.available !== false : false
    readonly property string title: root.song && root.song.title ? String(root.song.title) : "Unknown"

    /** A click on the row moves the list's cursor to it. */
    signal focusRequested()
    signal playRequested()

    implicitHeight: 32
    activeFocusOnTab: false

    function formatDuration(seconds) {
        const value = Number(seconds);
        if (!isFinite(value) || value <= 0) return "\u2014";
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = function(number) { return number < 10 ? "0" + number : String(number); };
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    Rectangle {
        anchors.fill: parent
        color: root.playing
            ? Qt.rgba(DesktopTheme.color.primary.r, DesktopTheme.color.primary.g,
                      DesktopTheme.color.primary.b, 0.1)
            : (root.focusedRow
                ? Qt.rgba(DesktopTheme.color.highlight.r, DesktopTheme.color.highlight.g,
                          DesktopTheme.color.highlight.b, 0.2)
                : (pointer.hovered
                    ? Qt.rgba(DesktopTheme.color.highlight.r, DesktopTheme.color.highlight.g,
                              DesktopTheme.color.highlight.b, 0.4)
                    : "transparent"))
    }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: rowMouse
        anchors.fill: parent
        kind: "song"
        publicId: String(root.song.publicId || "")
        onClicked: mouse => { if (mouse.button === Qt.LeftButton) root.focusRequested(); }
        onPlayRequested: root.playRequested()
        onMenuRequested: (x, y) => itemContextMenu.openFor(x, y, "song", root.song)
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
            pointed: pointer.hovered
            onPlayRequested: root.playRequested()
        }

        DesktopText {
            width: root.titleWidth
            height: row.height
            text: root.title + (root.available ? "" : " \u00B7 Unavailable")
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            color: root.playing ? DesktopTheme.color.accentText
                : (root.available ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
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
            color: DesktopTheme.color.mutedForeground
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
            color: DesktopTheme.color.mutedForeground
            leftPadding: 8
            rightPadding: 8
            elide: Text.ElideRight
            verticalAlignment: Text.AlignVCenter
        }

        DesktopText {
            width: 64
            height: row.height
            text: root.formatDuration(root.song
                ? (root.song.length !== undefined ? root.song.length : root.song.duration) : 0)
            typeRole: DesktopTheme.text.monoSm
            color: DesktopTheme.color.mutedForeground
            horizontalAlignment: Text.AlignRight
            verticalAlignment: Text.AlignVCenter
        }
    }

    readonly property real quarterWidth: Math.max(0,
        Math.min(Math.round(row.width * 0.25), Math.floor(Math.max(0, row.width - 104) / 2)))
    readonly property real titleWidth: Math.max(0, row.width - 40 - 64 - quarterWidth * 2)

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "columnBrowserSongContextMenu"
        contextItem: root.song || ({})
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
    }
}
