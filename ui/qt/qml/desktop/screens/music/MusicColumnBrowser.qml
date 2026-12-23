import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Genre, artist and album columns that narrow each other, above the songs that match. The divider between them can be
 * dragged, a double click on it restores the even split, and this device keeps its place for the account.
 */
FocusScope {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property var genres: root.sortedByLabel(genresRead.rows
        .map(genre => ({ id: String(genre.publicId || genre.slug || genre.name || ""),
                         slug: String(genre.slug || genre.name || ""), label: String(genre.name || "") }))
        .filter(genre => genre.id.length > 0))
    readonly property var artists: root.sortedByLabel(root.rowsOf(artistsRead)
        .map(artist => ({ id: String(artist.publicId || ""), label: String(artist.name || "") }))
        .filter(artist => artist.id.length > 0 && artist.label.length > 0))
    readonly property var albums: root.sortedByLabel(root.rowsOf(albumsRead)
        .map(album => ({ id: String(album.publicId || ""), label: String(album.title || "Untitled"),
                         sublabel: album.artistName || String(album.year || ""), artworkUrl: album.artworkUrl }))
        .filter(album => album.id.length > 0))
    readonly property var songs: root.rowsOf(songsRead)

    property string selectedGenreId: ""
    property string selectedArtistId: ""
    property string selectedAlbumId: ""
    /** The names stay while a new read no longer lists the selected item. */
    property string selectedGenreSlug: ""
    property string selectedArtistName: ""
    property string selectedAlbumTitle: ""

    /** The height of the upper columns; -1 for the even split. */
    property real columnSplitPx: Number(views.recall("columnSplit", -1)) || -1
    property string focusedColumn: "genre"
    property int focusedSongIndex: 0

    readonly property real handleHeight: 4
    readonly property real minPane: 80
    readonly property real topHeight: {
        const available = Math.max(0, root.height - root.handleHeight);
        if (root.columnSplitPx > 0) {
            return Math.max(root.minPane, Math.min(root.columnSplitPx,
                Math.max(root.minPane, available - root.minPane)));
        }
        return Math.max(root.minPane, Math.round(available * 0.5));
    }
    readonly property var columnFocusOrder: ["genre", "artist", "album", "song"]

    readonly property alias player: player
    readonly property alias genreColumn: genreColumn
    readonly property alias artistColumn: artistColumn
    readonly property alias albumColumn: albumColumn
    readonly property alias songsList: songsList
    readonly property alias handle: resizeHandle
    readonly property alias songsHeader: songHeaderBar
    readonly property alias songTableHeader: songTableHeaderItem

    onSongsChanged: root.focusedSongIndex = Math.max(0, Math.min(root.focusedSongIndex, root.songs.length - 1))
    onFocusedSongIndexChanged: songsList.positionViewAtIndex(root.focusedSongIndex, ListView.Contain)

    function sortedByLabel(rows) {
        return rows.sort((a, b) => a.label.localeCompare(b.label));
    }

    /** The rows of the current choice; those of the one before go as soon as another is made. */
    function rowsOf(read) {
        return read.loading ? [] : read.rows;
    }

    /** The entry of a column with the ID, or an empty object. */
    function entryOf(entries, id) {
        return entries.find(entry => entry.id === id) || {};
    }

    function selectGenre(id) {
        if (root.selectedGenreId === id) return;
        root.selectedGenreId = id;
        root.selectedGenreSlug = root.entryOf(root.genres, id).slug || "";
        root.selectedArtistId = "";
        root.selectedArtistName = "";
        root.selectedAlbumId = "";
        root.selectedAlbumTitle = "";
    }

    function selectArtist(id) {
        if (root.selectedArtistId === id) return;
        root.selectedArtistId = id;
        root.selectedArtistName = root.entryOf(root.artists, id).label || "";
        root.selectedAlbumId = "";
        root.selectedAlbumTitle = "";
    }

    function selectAlbum(id) {
        if (root.selectedAlbumId === id) return;
        root.selectedAlbumId = id;
        root.selectedAlbumTitle = root.entryOf(root.albums, id).label || "";
    }

    function playSong(index) {
        player.play({
            kind: "songs", songs: root.songs, index: index,
            sourceId: root.selectedAlbumId || root.selectedArtistId || root.selectedGenreId || "songs",
            name: root.selectedAlbumTitle || root.selectedArtistName || (root.selectedGenreId.length > 0 ? "Songs by genre" : "Songs"),
            from: { artistName: root.selectedArtistName, albumName: root.selectedAlbumTitle, albumId: root.selectedAlbumId }
        });
    }

    function focusColumn(column) {
        if (root.columnFocusOrder.indexOf(column) < 0) return;
        root.focusedColumn = column;
        root.forceActiveFocus();
    }

    function selectFocusedColumnItem(delta) {
        let items = [];
        let selected = "";
        let select = null;
        if (root.focusedColumn === "genre") {
            items = root.genres;
            selected = root.selectedGenreId;
            select = root.selectGenre;
        } else if (root.focusedColumn === "artist") {
            items = root.artists;
            selected = root.selectedArtistId;
            select = root.selectArtist;
        } else if (root.focusedColumn === "album") {
            items = root.albums;
            selected = root.selectedAlbumId;
            select = root.selectAlbum;
        } else {
            if (root.songs.length === 0) return;
            const nextSong = Math.max(0, Math.min(root.songs.length - 1,
                root.focusedSongIndex + delta));
            root.focusedSongIndex = nextSong;
            return;
        }
        if (!items || items.length === 0) return;
        let index = -1;
        for (let i = 0; i < items.length; ++i) {
            if (String(items[i].id) === String(selected)) {
                index = i;
                break;
            }
        }
        const next = index < 0 ? (delta > 0 ? 0 : items.length - 1)
            : Math.max(0, Math.min(items.length - 1, index + delta));
        if (next >= 0 && next < items.length) select(String(items[next].id));
    }

    function focusInitial() {
        root.forceActiveFocus();
    }

    function splitAt(pixels) {
        root.columnSplitPx = pixels;
        views.remember("columnSplit", pixels);
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) {
            const read = { album: albumsRead, artist: artistsRead, song: songsRead }[kind];
            if (read) read.refresh();
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Tab || event.key === Qt.Key_Backtab) {
            const current = root.columnFocusOrder.indexOf(root.focusedColumn);
            const direction = event.key === Qt.Key_Backtab || event.modifiers & Qt.ShiftModifier ? -1 : 1;
            const next = (Math.max(0, current) + direction + root.columnFocusOrder.length)
                % root.columnFocusOrder.length;
            root.focusedColumn = root.columnFocusOrder[next];
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Up) {
            root.selectFocusedColumnItem(-1);
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Down) {
            root.selectFocusedColumnItem(1);
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Home || event.key === Qt.Key_End) {
            if (root.focusedColumn === "song" && root.songs.length > 0) {
                root.focusedSongIndex = event.key === Qt.Key_Home ? 0 : root.songs.length - 1;
            } else if (root.focusedColumn !== "song") {
                root.selectFocusedColumnItem(event.key === Qt.Key_Home ? -10000 : 10000);
            }
            event.accepted = true;
            return;
        }
        if ((event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space)
                && root.focusedColumn === "song" && root.songs.length > 0) {
            root.playSong(root.focusedSongIndex);
            event.accepted = true;
        }
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    DesktopViewMemory {
        id: views
        auth: root.auth
    }

    ClientRead {
        id: genresRead
        client: root.client
        name: "library.genres"
    }

    ClientRead {
        id: artistsRead
        client: root.client
        name: "library.artists"
        parameters: Object.assign({ limit: 100, sort: "name", order: "asc" },
            root.selectedGenreSlug.length > 0 ? { genre: root.selectedGenreSlug } : {})
    }

    ClientRead {
        id: albumsRead
        client: root.client
        name: "library.albums"
        parameters: Object.assign({ limit: 100, sort: "title", order: "asc" },
            root.selectedArtistId.length > 0 ? { artistId: root.selectedArtistId } : {})
    }

    ClientRead {
        id: songsRead
        client: root.client
        name: "library.songs"
        parameters: Object.assign({ limit: 100 },
            root.selectedAlbumId.length > 0 ? { albumId: root.selectedAlbumId }
                : (root.selectedArtistId.length > 0 ? { artistId: root.selectedArtistId } : {}),
            root.selectedGenreSlug.length > 0 ? { genres: root.selectedGenreSlug } : {})
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background

        Column {
            anchors.fill: parent
            spacing: 0

            Item {
                id: columnsPane
                width: parent.width
                height: root.topHeight

                Row {
                    anchors.fill: parent
                    spacing: 0

                    MusicBrowserColumn {
                        id: genreColumn
                        objectName: "columnBrowserGenres"
                        width: parent.width / 3
                        height: parent.height
                        title: "Genre"
                        items: root.genres
                        selectedId: root.selectedGenreId
                        loading: genresRead.loading
                        errorMessage: genresRead.errorMessage
                        isFocused: root.focusedColumn === "genre"
                        onFocused: root.focusColumn("genre")
                        onItemSelected: function(id) { root.selectGenre(id); }
                        onRetryRequested: genresRead.retry()
                    }

                    MusicBrowserColumn {
                        id: artistColumn
                        objectName: "columnBrowserArtists"
                        width: parent.width / 3
                        height: parent.height
                        title: "Artist"
                        items: root.artists
                        selectedId: root.selectedArtistId
                        loading: artistsRead.loading
                        errorMessage: artistsRead.errorMessage
                        isFocused: root.focusedColumn === "artist"
                        onFocused: root.focusColumn("artist")
                        onItemSelected: function(id) { root.selectArtist(id); }
                        onRetryRequested: artistsRead.retry()
                    }

                    MusicBrowserColumn {
                        id: albumColumn
                        objectName: "columnBrowserAlbums"
                        width: parent.width / 3
                        height: parent.height
                        title: "Album"
                        items: root.albums
                        selectedId: root.selectedAlbumId
                        loading: albumsRead.loading
                        errorMessage: albumsRead.errorMessage
                        isFocused: root.focusedColumn === "album"
                        onFocused: root.focusColumn("album")
                        onItemSelected: function(id) { root.selectAlbum(id); }
                        onRetryRequested: albumsRead.retry()
                    }
                }
            }

            Rectangle {
                id: resizeHandle
                objectName: "columnBrowserHandle"
                width: parent.width
                height: root.handleHeight
                color: DesktopTheme.color.border

                Rectangle {
                    anchors.centerIn: parent
                    width: 32
                    height: 1
                    radius: 1
                    color: Qt.rgba(DesktopTheme.color.mutedForeground.r,
                                   DesktopTheme.color.mutedForeground.g,
                                   DesktopTheme.color.mutedForeground.b, 0.3)
                }

                MouseArea {
                    id: handleMouse
                    anchors.fill: parent
                    acceptedButtons: Qt.LeftButton
                    hoverEnabled: true
                    cursorShape: Qt.SizeVerCursor
                    property bool dragging: false
                    onPressed: function(mouse) {
                        dragging = true;
                        mouse.accepted = true;
                    }
                    onPositionChanged: function(mouse) {
                        if (!dragging) return;
                        const point = mapToItem(root, mouse.x, mouse.y);
                        const available = Math.max(root.minPane, root.height - root.minPane - root.handleHeight);
                        root.columnSplitPx = Math.max(root.minPane, Math.min(point.y, available));
                    }
                    onReleased: {
                        dragging = false;
                        views.remember("columnSplit", root.columnSplitPx);
                    }
                    onCanceled: dragging = false
                    onDoubleClicked: root.splitAt(-1)
                }
            }

            Item {
                id: songsSection
                width: parent.width
                height: Math.max(0, parent.height - columnsPane.height - root.handleHeight)

                Rectangle {
                    id: songHeaderBar
                    objectName: "columnBrowserSongHeader"
                    width: parent.width
                    height: 32
                    color: Qt.rgba(DesktopTheme.color.muted.r, DesktopTheme.color.muted.g,
                                   DesktopTheme.color.muted.b, 0.3)

                    Rectangle {
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.bottom: parent.bottom
                        height: 1
                        color: DesktopTheme.color.border
                    }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 12
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Songs"
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        anchors.right: parent.right
                        anchors.rightMargin: 12
                        anchors.verticalCenter: parent.verticalCenter
                        visible: root.songs.length > 0
                        text: root.songs.length > 0 ? String(root.songs.length) : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                Rectangle {
                    id: songTableHeaderItem
                    objectName: "columnBrowserSongTableHeader"
                    anchors.top: songHeaderBar.bottom
                    width: parent.width
                    height: 30
                    color: Qt.rgba(DesktopTheme.color.muted.r, DesktopTheme.color.muted.g,
                                   DesktopTheme.color.muted.b, 0.3)

                    Rectangle {
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.bottom: parent.bottom
                        height: 1
                        color: DesktopTheme.color.border
                    }

                    Row {
                        id: songTableHeaderRow
                        anchors.fill: parent
                        anchors.leftMargin: 8
                        anchors.rightMargin: 8
                        readonly property real quarterWidth: Math.max(0,
                            Math.min(Math.round(width * 0.25), Math.floor(Math.max(0, width - 104) / 2)))
                        readonly property real titleWidth: Math.max(0, width - 40 - 64 - quarterWidth * 2)

                        DesktopText {
                            width: 40
                            height: songTableHeaderRow.height
                            text: "#"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            horizontalAlignment: Text.AlignRight
                            rightPadding: 8
                            verticalAlignment: Text.AlignVCenter
                        }

                        DesktopText {
                            width: songTableHeaderRow.titleWidth
                            height: songTableHeaderRow.height
                            text: "Title"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            leftPadding: 8
                            elide: Text.ElideRight
                            verticalAlignment: Text.AlignVCenter
                        }

                        DesktopText {
                            width: songTableHeaderRow.quarterWidth
                            height: songTableHeaderRow.height
                            text: "Artist"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            leftPadding: 8
                            elide: Text.ElideRight
                            verticalAlignment: Text.AlignVCenter
                            visible: width > 0
                        }

                        DesktopText {
                            width: songTableHeaderRow.quarterWidth
                            height: songTableHeaderRow.height
                            text: "Album"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            leftPadding: 8
                            elide: Text.ElideRight
                            verticalAlignment: Text.AlignVCenter
                            visible: width > 0
                        }

                        DesktopText {
                            width: 64
                            height: songTableHeaderRow.height
                            text: "Time"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            horizontalAlignment: Text.AlignRight
                            verticalAlignment: Text.AlignVCenter
                        }
                    }
                }

                Item {
                    id: songListArea
                    anchors.top: songTableHeaderItem.bottom
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.bottom: parent.bottom

                    DesktopSpinner {
                        anchors.centerIn: parent
                        visible: songsRead.loading
                        width: 22
                        height: 22
                    }

                    Column {
                        anchors.centerIn: parent
                        visible: !songsRead.loading && songsRead.errorMessage.length > 0
                        spacing: 6

                        DesktopText {
                            anchors.horizontalCenter: parent.horizontalCenter
                            width: Math.min(implicitWidth, 360)
                            text: songsRead.errorMessage
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                            horizontalAlignment: Text.AlignHCenter
                        }

                        DesktopButton {
                            objectName: "columnBrowserSongsRetry"
                            anchors.horizontalCenter: parent.horizontalCenter
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: songsRead.retry()
                        }
                    }

                    DesktopText {
                        anchors.centerIn: parent
                        visible: !songsRead.loading && songsRead.errorMessage.length === 0 && root.songs.length === 0
                        text: "No songs"
                        typeRole: DesktopTheme.text.body
                        color: DesktopTheme.color.mutedForeground
                    }

                    ListView {
                        id: songsList
                        objectName: "columnBrowserSongs"
                        anchors.fill: parent
                        visible: !songsRead.loading && songsRead.errorMessage.length === 0
                        clip: true
                        spacing: 0
                        model: DesktopRowModel { items: root.songs }
                        boundsBehavior: Flickable.StopAtBounds
                        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                        delegate: MusicColumnSongRow {
                            objectName: "columnBrowserSong-" + index
                            width: songsList.width
                            song: JSON.parse(model.json)
                            songIndex: index
                            focusedRow: root.focusedColumn === "song" && root.focusedSongIndex === index
                            client: root.client
                            api: root.api
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            onFocusRequested: {
                                root.focusColumn("song");
                                root.focusedSongIndex = songIndex;
                            }
                            onPlayRequested: root.playSong(songIndex)
                        }
                    }
                }
            }
        }
    }
}
