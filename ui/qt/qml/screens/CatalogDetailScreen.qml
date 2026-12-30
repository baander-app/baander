import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components
import "musicTiles.js" as Tiles

/**
 * An album, an artist or a playlist: at the left its picture, what is known of it, Play and Shuffle, and at the right its
 * songs, for an artist with the albums above them.
 */
FocusScope {
    id: root
    objectName: "catalogDetailScreen"
    /** The client core's names for the member who listens. */
    property var client: null
    /** `album`, `artist` or `playlist`. */
    property string kind: ""
    property string publicId: ""
    /** The song that the player has. */
    property string playingId: ""

    readonly property bool isArtist: root.kind === "artist"
    readonly property var item: itemRead.value ?? ({})
    readonly property bool ready: !stateView.isNeeded
    readonly property string title: root.item.title || root.item.name || ""
    readonly property var songs: root.isArtist ? songsRead.rows : root.item.songs ?? []
    readonly property bool playable: root.isArtist ? songsRead.rows.length > 0 : root.item.playable === true

    readonly property alias stateView: stateView
    readonly property alias picture: picture
    readonly property alias titleText: titleLabel
    readonly property alias factsText: factsLabel
    readonly property alias playButton: playButton
    readonly property alias shuffleButton: shuffleButton
    readonly property alias music: music
    readonly property alias emptyState: emptyState

    signal playRequested(var wanted)
    signal itemActivated(string kind, string publicId, var item)

    /** What the client core's `music.tracks` plays of this page. */
    function wanted(more): var {
        const known = { publicId: root.publicId, title: root.title, name: root.title, artworkUrl: root.item.artworkUrl || "" };
        const all = root.isArtist ? { kind: "artist", item: known }
            : { kind: "songs", songs: root.songs, sourceId: root.publicId, name: root.title };
        return Object.assign(all, more);
    }

    function playFrom(index) {
        root.playRequested({ kind: "songs", songs: root.songs, sourceId: root.publicId, name: root.title, index: index });
    }

    /** Where the focus was last at the left, or Play. */
    property Item lastButton: playButton
    function focusButton(): bool {
        if (!root.playable) return false;
        root.lastButton.forceActiveFocus();
        return true;
    }

    property bool wasAtRight: false
    function keepButton(button) {
        root.lastButton = button;
        root.wasAtRight = false;
    }

    function focusInitial() {
        if (!root.ready) return stateView.focusInitial();
        if (root.wasAtRight && music.focusInitial()) return;
        if (!root.focusButton() && !music.focusInitial()) emptyState.focusInitial();
    }

    /** The page is there, or a part of it that had the focus has gone. */
    function keepFocus() {
        if (!root.visible || !root.activeFocus) return;
        // A list that has become empty still has the focus, and so has the button that stood in its place.
        const isAtRight = music.isEmpty ? emptyState.activeFocus : music.activeFocus && !emptyState.activeFocus;
        if (!root.ready || !(playButton.activeFocus || shuffleButton.activeFocus || isAtRight)) root.focusInitial();
    }

    onReadyChanged: Qt.callLater(root.keepFocus)
    onPlayableChanged: Qt.callLater(root.keepFocus)

    ClientRead {
        id: itemRead
        client: root.client
        name: root.publicId.length > 0 ? "library." + root.kind : ""
        parameters: ({ publicId: root.publicId })
    }

    WholeRead {
        id: albumsRead
        client: root.client
        name: root.isArtist ? "library.albums" : ""
        parameters: ({ artistId: root.publicId, sort: "year", order: "desc" })
    }

    ClientRead {
        id: songsRead
        client: root.client
        name: root.isArtist ? "library.songs" : ""
        parameters: ({ artistId: root.publicId, sort: "title", order: "asc" })
        // After an error the core reads again what is there, and the end may still be near.
        onProgressChanged: if (!songsRead.loadingMore && songsRead.moreError.length === 0) music.list.askForMore()
    }

    Item {
        id: about
        x: Theme.space.md
        width: Math.round(Math.min(root.height * 0.43, (root.width - 2 * Theme.space.md) * 0.36))
        height: root.height
        visible: root.ready

        ArtworkImage {
            id: picture
            objectName: "detailPicture"
            width: about.width
            height: about.width
            standIn: NameLetters.initialOf(root.title)
            sources: root.item.artworkUrls ?? (root.item.artworkUrl ? [root.item.artworkUrl] : [])
        }

        TypeText {
            id: titleLabel
            objectName: "detailTitle"
            anchors.top: picture.bottom
            anchors.topMargin: Theme.space.sm
            width: about.width
            text: root.title
            typeRole: Theme.text.titleLg
            wrapMode: Text.Wrap
            // Four lines leave Play and Shuffle on the page.
            maximumLineCount: 4
            Accessible.role: Accessible.Heading
            Accessible.name: root.title
        }

        TypeText {
            id: artistLabel
            objectName: "detailArtist"
            anchors.top: titleLabel.bottom
            anchors.topMargin: Theme.space.xs
            width: about.width
            visible: text.length > 0
            text: root.item.artistName || ""
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
        }

        TypeText {
            id: factsLabel
            objectName: "detailFacts"
            anchors.top: artistLabel.visible ? artistLabel.bottom : titleLabel.bottom
            anchors.topMargin: artistLabel.visible ? 0 : Theme.space.xs
            width: about.width
            visible: text.length > 0
            text: root.isArtist ? (albumsRead.total === 1 ? "1 album" : albumsRead.total > 0 ? albumsRead.total + " albums" : "")
                : root.item.detailText || ""
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
            maximumLineCount: 2
        }

        Flow {
            anchors.top: factsLabel.visible ? factsLabel.bottom : artistLabel.visible ? artistLabel.bottom : titleLabel.bottom
            anchors.topMargin: Theme.space.sm + Theme.space.xs
            width: about.width
            spacing: Theme.space.sm
            visible: root.playable

            FocusButton {
                id: playButton
                objectName: "detailPlay"
                text: "Play"
                icon: "play"
                variant: "primary"
                onActivated: root.playRequested(root.wanted({}))
                onActiveFocusChanged: if (playButton.activeFocus) root.keepButton(playButton)
            }

            FocusButton {
                id: shuffleButton
                objectName: "detailShuffle"
                text: "Shuffle"
                icon: "shuffle"
                iconOnly: true
                width: Theme.row.listHeight
                onActivated: root.playRequested(root.wanted({ shuffle: true }))
                onActiveFocusChanged: if (shuffleButton.activeFocus) root.keepButton(shuffleButton)
            }
        }
    }

    MusicPage {
        id: music
        x: about.x + about.width + Theme.space.lg
        width: root.width - x
        height: root.height
        visible: root.ready
        rows: root.isArtist && albumsRead.rows.length > 0 ? [{ id: "albums", title: "Albums", items: albumsRead.rows.map(Tiles.album) }] : []
        listTitle: root.isArtist ? "Songs" : ""
        reads: root.isArtist ? [albumsRead, songsRead] : []
        list.items: root.songs
        list.numbered: root.kind === "album"
        list.albumArtist: root.item.artistName || ""
        list.playingId: root.playingId
        list.onItemActivated: index => root.playFrom(index)
        list.onEndNear: if (root.isArtist) songsRead.more()
        onTileActivated: (kind, publicId) => root.itemActivated(kind, publicId, null)
        onActiveFocusChanged: if (music.activeFocus && !music.isEmpty) root.wasAtRight = true
        onIsEmptyChanged: Qt.callLater(root.keepFocus)

        ListState {
            id: emptyState
            objectName: "detailEmptyState"
            anchors.fill: parent
            visible: music.isEmpty
            state: "emptyHome"
            heading: root.kind === "album" ? "This album has no songs" : root.isArtist ? "There is no music by this artist" : "This playlist has no songs yet"
            message: root.kind === "playlist" ? "Songs that are added to it on another device stand here." : "They appear here after a library scan."
            onRetryRequested: itemRead.retry()
        }
    }

    ReadState {
        id: stateView
        objectName: "detailState"
        anchors.fill: parent
        read: !root.isArtist || itemRead.loading || itemRead.errorMessage.length > 0 ? itemRead
            : albumsRead.loading || albumsRead.errorMessage.length > 0 ? albumsRead : songsRead
    }

    Keys.onPressed: function(event) {
        event.accepted = false;
        if (!root.ready) return;
        const button = root.Window.activeFocusItem;
        if (event.key === Qt.Key_Right && playButton.activeFocus) {
            shuffleButton.forceActiveFocus();
            event.accepted = true;
        } else if (event.key === Qt.Key_Right && shuffleButton.activeFocus) {
            event.accepted = music.focusNear(button.mapToItem(music, 0, button.height / 2).y);
        } else if (event.key === Qt.Key_Left && shuffleButton.activeFocus) {
            playButton.forceActiveFocus();
            event.accepted = true;
        } else if (event.key === Qt.Key_Left && music.activeFocus) {
            event.accepted = root.focusButton();
        }
    }
}
