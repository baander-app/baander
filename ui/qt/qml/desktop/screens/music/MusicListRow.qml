import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One song of the list view with the columns of `layout`. A click shows it in the context panel; a double click, the
 * play button, Return, Enter or Space plays it.
 */
FocusScope {
    id: root
    property var song: ({})
    property int songIndex: 0
    /** The `MusicListColumns` that the header above shares. */
    required property var layout
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property bool available: root.song.available !== false
    readonly property bool playing: itemContextMenu.player.isCurrent(String(root.song.publicId || ""))
    readonly property bool selected: pointerArea.selected
    readonly property alias contextMenu: itemContextMenu

    signal activated()

    implicitHeight: 32
    activeFocusOnTab: true

    function formatDate(text) {
        const date = new Date(text);
        return isNaN(date.getTime()) ? text : date.toLocaleDateString();
    }

    function cellText(columnId) {
        const item = root.song;
        switch (columnId) {
        case "title": return String(item.title || "Unknown") + (root.available ? "" : " \u00B7 Unavailable");
        case "artist": return String(item.artistName || "");
        case "album": return String(item.albumName || "");
        case "year": return String(item.year || "");
        case "genre": return String(item.genre || "");
        case "duration": return itemContextMenu.player.formatDuration(item.length || item.duration) || "\u2014";
        case "bitrate": return item.bitrate > 0 ? Math.round(item.bitrate / 1000) + " kbps" : "";
        case "format": return String(item.format || "");
        case "createdAt": return item.createdAt ? root.formatDate(String(item.createdAt)) : "";
        }
        return "";
    }

    Rectangle {
        anchors.fill: parent
        color: root.playing ? Qt.alpha(DesktopTheme.color.primary, 0.1)
            : (root.selected || pointer.hovered ? DesktopTheme.color.highlight : "transparent")
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.sm
    }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: pointerArea
        anchors.fill: parent
        kind: "song"
        publicId: String(root.song.publicId || "")
        onPlayRequested: root.activated()
        onMenuRequested: (x, y) => itemContextMenu.openFor(x, y, "song", root.song)
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.sm
    }

    Row {
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8

        Repeater {
            model: root.layout.shown

            delegate: Item {
                id: cell
                required property var modelData
                readonly property string columnId: modelData.id
                readonly property bool mono: columnId === "duration" || columnId === "bitrate" || columnId === "format"
                width: root.layout.fitted[cell.columnId] || 0
                height: parent.height

                MusicSongIndex {
                    anchors.fill: parent
                    visible: cell.columnId === "#"
                    number: String(root.songIndex + 1)
                    songTitle: String(root.song.title || "Unknown")
                    available: root.available
                    playing: root.playing
                    pointed: pointer.hovered
                    onPlayRequested: root.activated()
                }

                DesktopText {
                    visible: cell.columnId !== "#"
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.margins: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.cellText(cell.columnId)
                    typeRole: cell.mono ? DesktopTheme.text.monoSm : DesktopTheme.text.bodySm
                    fontWeight: cell.columnId === "title" ? 500 : 400
                    color: {
                        if (cell.columnId !== "title" || !root.available) return DesktopTheme.color.mutedForeground;
                        return root.playing ? DesktopTheme.color.accentText : DesktopTheme.color.foreground;
                    }
                    elide: Text.ElideRight
                }
            }
        }
    }

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicListRowContextMenu"
        contextItem: root.song
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: event => {
        if (event.key !== Qt.Key_Return && event.key !== Qt.Key_Enter && event.key !== Qt.Key_Space) return;
        root.activated();
        event.accepted = true;
    }
}
