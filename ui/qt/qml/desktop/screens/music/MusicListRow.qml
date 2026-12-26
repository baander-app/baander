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
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property bool available: root.song.available !== false
    readonly property bool playing: player.isCurrent(String(root.song.publicId || ""))
    readonly property bool selected: pointerArea.selected
    /** The `MusicSongSelection` of the list. */
    property var selection: null
    readonly property alias marked: pointerArea.marked
    /** Secondary text, which is stronger on the fill of a selected row. */
    readonly property color quietColor: root.marked ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
    readonly property alias contextMenu: itemContextMenu

    signal activated()

    implicitHeight: DesktopTheme.scaled(32)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.playing ? "Playing" : ""].concat(root.layout.shown.map(column => root.cellText(column.id)))
        .filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selection !== null ? root.marked : root.selected
    Accessible.onPressAction: root.activated()

    function cellText(columnId) {
        const item = root.song;
        switch (columnId) {
        case "title": return String(item.title || "Unknown") + (root.available ? "" : " \u00B7 Unavailable");
        case "artist": return String(item.artistName || "");
        case "album": return String(item.albumName || "");
        case "year": return String(item.year || "");
        case "genre": return String(item.genre || "");
        case "duration": return item.lengthText || "\u2014";
        case "bitrate": return String(item.bitrateText || "");
        case "format": return String(item.format || "");
        case "createdAt": return DesktopRelativeTime.date(item.createdAt);
        }
        return "";
    }

    Rectangle {
        anchors.fill: parent
        color: root.marked ? DesktopTheme.color.selected : root.playing ? Qt.alpha(DesktopTheme.color.primary, 0.1)
            : (root.selected || pointer.hovered ? DesktopTheme.color.highlight : "transparent")
        radius: DesktopTheme.radius.sm
    }

    DesktopFocusRing { inset: true; controlRadius: DesktopTheme.radius.sm }

    HoverHandler { id: pointer }

    MusicItemArea {
        id: pointerArea
        anchors.fill: parent
        kind: "song"
        publicId: String(root.song.publicId || "")
        selection: root.selection
        onPlayRequested: root.activated()
        onMenuRequested: (x, y) => itemContextMenu.openForRow(x, y, root.song, pointerArea)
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

                Loader {
                    anchors.fill: parent
                    active: cell.columnId === "#"
                    sourceComponent: MusicSongIndex {
                        number: String(root.songIndex + 1)
                        songTitle: String(root.song.title || "Unknown")
                        available: root.available
                        playing: root.playing
                        marked: root.marked
                        pointed: pointer.hovered
                        onPlayRequested: root.activated()
                    }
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
                        if (cell.columnId !== "title" || !root.available) return root.quietColor;
                        return root.playing ? (root.marked ? DesktopTheme.color.stateAccentText : DesktopTheme.color.accentText) : DesktopTheme.color.foreground;
                    }
                    elide: Text.ElideRight
                }
            }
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
        if (root.selection !== null && root.selection.takesKey(event, String(root.song.publicId || ""))) return;
        if (DesktopKeys.presses(event)) root.activated();
        else if (DesktopKeys.opensMenu(event)) pointerArea.menuRequested(root.width / 2, root.height);
        else return;
        event.accepted = true;
    }
}
