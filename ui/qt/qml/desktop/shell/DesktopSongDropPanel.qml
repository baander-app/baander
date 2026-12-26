import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/** Takes the place of the sidebar while songs are dragged, and shows where they can go. */
Rectangle {
    id: root
    objectName: "desktopSongDropPanel"
    property var client: null
    property var controller: null
    property var auth: null

    readonly property alias read: playlistsRead
    readonly property alias list: list
    /** The songs of a list that is a playlist already go to the others. */
    readonly property string ownPlaylist: DesktopSongDrag.origin && DesktopSongDrag.origin.playlist ? String(DesktopSongDrag.origin.playlist.publicId) : ""

    /**
     * False while the pointer is still near the row that the drag began at: beside the icon rail the panel lies over that
     * row, and one of its places can come up right under the pointer.
     */
    property bool open: false
    property point startedAt: Qt.point(0, 0)

    visible: DesktopSongDrag.active
    color: DesktopTheme.color.sidebar

    Rectangle {
        anchors.right: parent.right
        width: 1
        height: parent.height
        color: DesktopTheme.color.border
    }

    ClientRead {
        id: playlistsRead
        /** After the first drag they are there at once. */
        property bool wanted: false
        client: root.client
        active: playlistsRead.wanted
        name: "library.playlists"
        parameters: ({ viewer: root.auth ? String(root.auth.publicId || "") : "", all: true })
    }

    onVisibleChanged: if (root.visible) playlistsRead.wanted = true

    function follow() {
        const place = DesktopSongDrag.position;
        const way = Math.max(Math.abs(place.x - root.startedAt.x), Math.abs(place.y - root.startedAt.y));
        if (way > 64 || !root.contains(root.mapFromItem(null, place.x, place.y))) root.open = true;
    }

    Connections {
        target: DesktopSongDrag
        function onActiveChanged() {
            root.open = false;
            root.startedAt = DesktopSongDrag.position;
            if (DesktopSongDrag.active) root.follow();
        }
        function onPositionChanged() { if (DesktopSongDrag.active && !root.open) root.follow(); }
    }

    component Heading: DesktopText {
        x: 12
        width: parent.width - 24
        height: DesktopTheme.scaled(28)
        verticalAlignment: Text.AlignVCenter
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    component Place: DropArea {
        id: place
        property string label: ""
        property string iconName: ""
        signal taken(var songs)

        x: 8
        width: parent ? parent.width - 16 : 0
        height: DesktopTheme.scaled(36)
        enabled: root.open
        keys: ["songs"]
        onDropped: drop => {
            drop.accept();
            place.taken(DesktopSongDrag.songs);
        }

        Rectangle {
            anchors.fill: parent
            radius: DesktopTheme.radius.md
            color: place.containsDrag ? DesktopTheme.color.selected : "transparent"
            border.width: place.containsDrag ? 2 : 1
            border.color: place.containsDrag ? DesktopTheme.color.ring : DesktopTheme.color.border
        }

        DesktopIcon {
            id: placeIcon
            x: 10
            anchors.verticalCenter: parent.verticalCenter
            name: place.iconName
            size: 14
            color: place.containsDrag ? DesktopTheme.color.stateAccentText : DesktopTheme.color.mutedForeground
        }

        DesktopText {
            anchors.left: placeIcon.right
            anchors.leftMargin: 8
            anchors.right: parent.right
            anchors.rightMargin: 8
            anchors.verticalCenter: parent.verticalCenter
            text: place.label
            typeRole: DesktopTheme.text.body
            color: DesktopTheme.color.foreground
        }
    }

    // The page beside the icon rail lies under the panel, and takes nothing between two places.
    DropArea {
        anchors.fill: parent
        keys: ["songs"]
    }

    Column {
        id: fixed
        width: parent.width
        topPadding: 12
        spacing: 4

        Heading { text: "Drop into" }
        Place {
            objectName: "dropPlayNext"
            label: "Play next"
            iconName: "next"
            onTaken: songs => MusicSongActions.queue(root, songs, "next")
        }
        Place {
            objectName: "dropQueue"
            label: "Add to queue"
            iconName: "queue"
            onTaken: songs => MusicSongActions.queue(root, songs, "last")
        }
        Place {
            objectName: "dropNewPlaylist"
            label: "New playlist"
            iconName: "plus"
            onTaken: songs => newDialog.openFor(MusicSongActions.idsOf(songs), DesktopSongDrag.text, true)
        }
        Heading { text: "Playlists" }
    }

    ListView {
        id: list
        objectName: "dropPlaylists"
        anchors.top: fixed.bottom
        anchors.topMargin: 4
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 8
        x: 8
        width: parent.width - 16
        clip: true
        spacing: 4
        boundsBehavior: Flickable.StopAtBounds
        model: playlistsRead.rows.filter(playlist => playlist.takesSongs && playlist.publicId !== root.ownPlaylist)
        delegate: Place {
            required property var modelData
            objectName: "dropPlaylist-" + modelData.publicId
            width: list.width
            label: String(modelData.name || "Playlist")
            iconName: "playlists"
            onTaken: songs => MusicSongActions.addToPlaylist(root, String(modelData.publicId), songs)
        }

        DesktopText {
            x: 4
            width: parent.width - 8
            visible: list.count === 0
            text: playlistsRead.loading ? "Loading playlists…" : (playlistsRead.errorMessage || "No other playlist takes songs from you.")
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    // A long list goes on while the pointer rests at its edge.
    Timer {
        interval: 16
        repeat: true
        running: root.visible && list.contentHeight > list.height
        onTriggered: {
            const place = list.mapFromItem(null, DesktopSongDrag.position.x, DesktopSongDrag.position.y);
            if (place.x < 0 || place.x > list.width || place.y < -8 || place.y > list.height + 8) return;
            const step = place.y < 28 ? -6 : (place.y > list.height - 28 ? 6 : 0);
            const y = Math.max(list.originY, Math.min(list.originY + list.contentHeight - list.height, list.contentY + step));
            if (y === list.contentY) return;
            list.contentY = y;
            DesktopSongDrag.placesMoved();
        }
    }

    MusicAddToPlaylistDialog {
        id: newDialog
        objectName: "dropNewPlaylistDialog"
        client: root.client
        auth: root.auth
    }
}
