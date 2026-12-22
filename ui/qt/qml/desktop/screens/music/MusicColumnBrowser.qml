import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Cascading Genre / Artist / Album columns over the catalog index routes with the song
 * table below, matching the web ColumnBrowserView: an equal three-column split over a
 * draggable 4 px divider, a "Songs" header bar and the web table columns.
 */
FocusScope {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    property var genres: []
    property var artists: []
    property var albums: []
    property var songs: []
    property string selectedGenreId: ""
    property string selectedGenreSlug: ""
    property string selectedArtistId: ""
    property string selectedAlbumId: ""
    property string selectedAlbumTitle: ""
    property string selectedArtistName: ""

    property bool genresLoading: false
    property bool artistsLoading: false
    property bool albumsLoading: false
    property bool songsLoading: false
    property string genresError: ""
    property string artistsError: ""
    property string albumsError: ""
    property string songsError: ""

    property int genresGeneration: 0
    property int artistsGeneration: 0
    property int albumsGeneration: 0
    property int songsGeneration: 0

    property real columnSplitPx: -1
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
    readonly property string currentTrackId: {
        if (!root.controller) return "";
        const engine = root.controller.musicEngine;
        if (engine && engine.currentTrack && engine.currentTrack.publicId) {
            return String(engine.currentTrack.publicId);
        }
        const queue = root.controller.playbackQueue;
        if (queue && queue.currentTrack && queue.currentTrack.publicId) {
            return String(queue.currentTrack.publicId);
        }
        return "";
    }
    readonly property var columnFocusOrder: ["genre", "artist", "album", "song"]

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias genreColumn: genreColumn
    readonly property alias artistColumn: artistColumn
    readonly property alias albumColumn: albumColumn
    readonly property alias songsList: songsList
    readonly property alias addDialog: addDialog
    readonly property alias handle: resizeHandle
    readonly property alias songsHeader: songHeaderBar
    readonly property alias songTableHeader: songTableHeaderItem

    onSongsChanged: {
        if (root.songs.length === 0) root.focusedSongIndex = 0;
        else root.focusedSongIndex = Math.max(0, Math.min(root.focusedSongIndex, root.songs.length - 1));
    }

    function parseArray(value) {
        return Array.isArray(value) ? value : [];
    }

    function genreLabel(genre) {
        return String(genre && genre.name ? genre.name : "");
    }

    function artistLabel(artist) {
        return String(artist && artist.name ? artist.name : "");
    }

    function albumArtistNames(album) {
        const list = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        return names.join(", ");
    }

    function albumArtwork(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function loadGenres() {
        const generation = ++root.genresGeneration;
        root.genresLoading = true;
        root.genresError = "";
        helper.get("/api/genres/", null, function(response) {
            if (generation !== root.genresGeneration) return;
            root.genresLoading = false;
            if (!helper.ok(response)) {
                root.genresError = helper.errorMessage(response, "Could not load genres.");
                return;
            }
            const raw = root.parseArray(helper.payload(response));
            const out = [];
            for (let i = 0; i < raw.length; ++i) {
                const item = raw[i] || {};
                const id = String(item.publicId || item.slug || item.name || "");
                if (id.length === 0) continue;
                out.push({
                    id: id,
                    slug: String(item.slug || item.name || ""),
                    label: root.genreLabel(item)
                });
            }
            out.sort(function(a, b) { return a.label.localeCompare(b.label); });
            root.genres = out;
        });
    }

    function loadArtists() {
        const generation = ++root.artistsGeneration;
        root.artistsLoading = true;
        root.artistsError = "";
        const query = { limit: 100, sort: "name", order: "asc" };
        if (root.selectedGenreSlug.length > 0) query.genre = root.selectedGenreSlug;
        helper.get("/api/artists/", query, function(response) {
            if (generation !== root.artistsGeneration) return;
            root.artistsLoading = false;
            if (!helper.ok(response)) {
                root.artistsError = helper.errorMessage(response, "Could not load artists.");
                return;
            }
            const raw = root.parseArray(helper.payload(response));
            const out = [];
            for (let i = 0; i < raw.length; ++i) {
                const item = raw[i] || {};
                const id = String(item.publicId || "");
                const label = root.artistLabel(item);
                if (id.length === 0 || label.length === 0) continue;
                out.push({ id: id, label: label });
            }
            out.sort(function(a, b) { return a.label.localeCompare(b.label); });
            root.artists = out;
        });
    }

    function loadAlbums() {
        const generation = ++root.albumsGeneration;
        root.albumsLoading = true;
        root.albumsError = "";
        const query = { limit: 100, sort: "title", order: "asc" };
        if (root.selectedArtistId.length > 0) query.artistId = root.selectedArtistId;
        helper.get("/api/albums/", query, function(response) {
            if (generation !== root.albumsGeneration) return;
            root.albumsLoading = false;
            if (!helper.ok(response)) {
                root.albumsError = helper.errorMessage(response, "Could not load albums.");
                return;
            }
            const raw = root.parseArray(helper.payload(response));
            const out = [];
            for (let i = 0; i < raw.length; ++i) {
                const item = raw[i] || {};
                const id = String(item.publicId || "");
                const label = String(item.title || "Untitled");
                if (id.length === 0) continue;
                const artists = root.albumArtistNames(item);
                const sublabel = artists.length > 0 ? artists : (item.year ? String(item.year) : "");
                out.push({
                    id: id,
                    label: label,
                    sublabel: sublabel,
                    artworkUrl: root.albumArtwork(item)
                });
            }
            out.sort(function(a, b) { return a.label.localeCompare(b.label); });
            root.albums = out;
        });
    }

    function loadSongs() {
        const generation = ++root.songsGeneration;
        root.songsLoading = true;
        root.songsError = "";
        const query = { limit: 100 };
        if (root.selectedAlbumId.length > 0) query.albumId = root.selectedAlbumId;
        if (root.selectedGenreSlug.length > 0) query.genres = root.selectedGenreSlug;
        if (root.selectedArtistId.length > 0 && root.selectedAlbumId.length === 0) query.artistId = root.selectedArtistId;
        helper.get("/api/songs/", query, function(response) {
            if (generation !== root.songsGeneration) return;
            root.songsLoading = false;
            if (!helper.ok(response)) {
                root.songsError = helper.errorMessage(response, "Could not load songs.");
                return;
            }
            root.songs = root.parseArray(helper.payload(response));
        });
    }

    function selectGenre(id) {
        if (root.selectedGenreId === id) return;
        root.selectedGenreId = id;
        root.selectedGenreSlug = "";
        for (let i = 0; i < root.genres.length; ++i) {
            if (String(root.genres[i].id) === String(id)) {
                root.selectedGenreSlug = String(root.genres[i].slug || "");
                break;
            }
        }
        root.selectedArtistId = "";
        root.selectedArtistName = "";
        root.selectedAlbumId = "";
        root.selectedAlbumTitle = "";
        root.loadArtists();
        root.loadAlbums();
        root.loadSongs();
    }

    function selectArtist(id) {
        if (root.selectedArtistId === id) return;
        root.selectedArtistId = id;
        root.selectedArtistName = "";
        for (let i = 0; i < root.artists.length; ++i) {
            if (String(root.artists[i].id) === String(id)) {
                root.selectedArtistName = String(root.artists[i].label || "");
                break;
            }
        }
        root.selectedAlbumId = "";
        root.selectedAlbumTitle = "";
        root.loadAlbums();
        root.loadSongs();
    }

    function selectAlbum(id) {
        if (root.selectedAlbumId === id) return;
        root.selectedAlbumId = id;
        root.selectedAlbumTitle = "";
        for (let i = 0; i < root.albums.length; ++i) {
            if (String(root.albums[i].id) === String(id)) {
                root.selectedAlbumTitle = String(root.albums[i].label || "");
                break;
            }
        }
        root.loadSongs();
    }

    function selectGenreId(id) {
        root.selectGenre(String(id || ""));
    }

    function playSong(index) {
        const song = root.songs[index];
        if (!song) return;
        if (song.available === false) {
            DesktopToasts.error("This song is unavailable.");
            return;
        }
        const extras = {
            artistName: root.selectedArtistName || String(song.artistName || ""),
            albumName: root.selectedAlbumTitle || String(song.albumName || ""),
            albumId: root.selectedAlbumId || String(song.albumId || "")
        };
        const sourceId = root.selectedAlbumId || root.selectedArtistId || root.selectedGenreId || "songs";
        const name = root.selectedAlbumTitle || root.selectedArtistName ||
            (root.selectedGenreId.length > 0 ? "Songs by genre" : "Songs");
        if (!player.playSongFromList(sourceId, name, root.songs, index, extras)) {
            DesktopToasts.error(player.lastError);
        }
    }

    function openSongDetails(index) {
        const song = root.songs[index];
        if (!song || !song.publicId || !root.router) return;
        root.router.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function openAddDialog(index) {
        const song = root.songs[index];
        if (!song || !song.publicId) return;
        addDialog.openFor(String(song.publicId), String(song.title || ""));
    }

    function reloadAll() {
        root.loadGenres();
        root.loadArtists();
        root.loadAlbums();
        root.loadSongs();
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

    Component.onCompleted: root.reloadAll()

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            // A new model scrolls the list to its start.
            const scrolled = songsList.contentY;
            helper.updateSaved(root, kind + "s", item);
            songsList.contentY = scrolled;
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

    MusicApi {
        id: helper
        api: root.api
    }

    MusicPlayer {
        id: player
        controller: root.controller
        api: root.api
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        api: root.api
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
                        loading: root.genresLoading
                        errorMessage: root.genresError
                        isFocused: root.focusedColumn === "genre"
                        onFocused: root.focusColumn("genre")
                        onItemSelected: function(id) { root.selectGenre(id); }
                        onRetryRequested: root.loadGenres()
                    }

                    MusicBrowserColumn {
                        id: artistColumn
                        objectName: "columnBrowserArtists"
                        width: parent.width / 3
                        height: parent.height
                        title: "Artist"
                        items: root.artists
                        selectedId: root.selectedArtistId
                        loading: root.artistsLoading
                        errorMessage: root.artistsError
                        isFocused: root.focusedColumn === "artist"
                        onFocused: root.focusColumn("artist")
                        onItemSelected: function(id) { root.selectArtist(id); }
                        onRetryRequested: root.loadArtists()
                    }

                    MusicBrowserColumn {
                        id: albumColumn
                        objectName: "columnBrowserAlbums"
                        width: parent.width / 3
                        height: parent.height
                        title: "Album"
                        items: root.albums
                        selectedId: root.selectedAlbumId
                        loading: root.albumsLoading
                        errorMessage: root.albumsError
                        isFocused: root.focusedColumn === "album"
                        onFocused: root.focusColumn("album")
                        onItemSelected: function(id) { root.selectAlbum(id); }
                        onRetryRequested: root.loadAlbums()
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
                    onReleased: dragging = false
                    onCanceled: dragging = false
                    onDoubleClicked: root.columnSplitPx = -1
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
                        visible: root.songsLoading
                        width: 22
                        height: 22
                    }

                    Column {
                        anchors.centerIn: parent
                        visible: !root.songsLoading && root.songsError.length > 0
                        spacing: 6

                        DesktopText {
                            anchors.horizontalCenter: parent.horizontalCenter
                            width: Math.min(implicitWidth, 360)
                            text: root.songsError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                            horizontalAlignment: Text.AlignHCenter
                        }

                        DesktopButton {
                            anchors.horizontalCenter: parent.horizontalCenter
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadSongs()
                        }
                    }

                    DesktopText {
                        anchors.centerIn: parent
                        visible: !root.songsLoading && root.songsError.length === 0 && root.songs.length === 0
                        text: "No songs"
                        typeRole: DesktopTheme.text.body
                        color: DesktopTheme.color.mutedForeground
                    }

                    ListView {
                        id: songsList
                        objectName: "columnBrowserSongs"
                        anchors.fill: parent
                        visible: !root.songsLoading && root.songsError.length === 0
                        clip: true
                        spacing: 0
                        model: root.songs
                        boundsBehavior: Flickable.StopAtBounds
                        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                        delegate: MusicColumnSongRow {
                            objectName: "columnBrowserSong-" + index
                            width: songsList.width
                            song: modelData || ({})
                            songIndex: index
                            playing: root.currentTrackId.length > 0
                                && String(modelData.publicId || "") === root.currentTrackId
                            focusedRow: root.focusedColumn === "song" && root.focusedSongIndex === index
                            api: root.api
                            controller: root.controller
                            router: root.router
                            auth: root.auth
                            onSelected: {
                                root.focusedColumn = "song";
                                root.focusedSongIndex = songIndex;
                                root.forceActiveFocus();
                                DesktopSelection.follow("song", String(modelData.publicId));
                            }
                            onPlayRequested: root.playSong(songIndex)
                        }
                    }
                }
            }
        }
    }
}
