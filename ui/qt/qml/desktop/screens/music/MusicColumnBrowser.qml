import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Cascading Genre / Artist / Album columns over the catalog index routes with a song list
 * below; shared by /music/songs and the column view of /music/browse.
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
    property string playbackError: ""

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

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias genreColumn: genreColumn
    readonly property alias artistColumn: artistColumn
    readonly property alias albumColumn: albumColumn
    readonly property alias songsList: songsList
    readonly property alias addDialog: addDialog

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
                out.push({ id: id, label: label, sublabel: sublabel });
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
        if (id.length === 0) {
            root.selectedGenreId = "";
            root.selectedGenreSlug = "";
            root.loadArtists();
            root.loadAlbums();
            root.loadSongs();
            return;
        }
        root.selectGenre(id);
    }

    function playSong(index) {
        const song = root.songs[index];
        if (!song) return;
        root.playbackError = "";
        if (song.available === false) {
            root.playbackError = "This song is unavailable.";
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
            root.playbackError = player.lastError;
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

    function focusInitial() {
        root.forceActiveFocus();
    }

    Component.onCompleted: root.reloadAll()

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
        onAdded: function(playlistPublicId, playlistName) {
            root.playbackError = "";
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 20
        spacing: 12

        Row {
            width: parent.width
            spacing: 10

            MusicBrowserColumn {
                id: genreColumn
                objectName: "columnBrowserGenres"
                width: Math.max(120, (parent.width - 20) / 3)
                height: 228
                title: "Genre"
                items: root.genres
                selectedId: root.selectedGenreId
                loading: root.genresLoading
                errorMessage: root.genresError
                emptyText: "No genres"
                onItemSelected: function(id) { root.selectGenre(id); }
                onRetryRequested: root.loadGenres()
            }

            MusicBrowserColumn {
                id: artistColumn
                objectName: "columnBrowserArtists"
                width: Math.max(120, (parent.width - 20) / 3)
                height: 228
                title: "Artist"
                items: root.artists
                selectedId: root.selectedArtistId
                loading: root.artistsLoading
                errorMessage: root.artistsError
                emptyText: "No artists"
                onItemSelected: function(id) { root.selectArtist(id); }
                onRetryRequested: root.loadArtists()
            }

            MusicBrowserColumn {
                id: albumColumn
                objectName: "columnBrowserAlbums"
                width: Math.max(120, (parent.width - 20) / 3)
                height: 228
                title: "Album"
                items: root.albums
                selectedId: root.selectedAlbumId
                loading: root.albumsLoading
                errorMessage: root.albumsError
                emptyText: "No albums"
                onItemSelected: function(id) { root.selectAlbum(id); }
                onRetryRequested: root.loadAlbums()
            }
        }

        Row {
            width: parent.width
            height: 22
            spacing: 8

            DesktopText {
                text: "Songs"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
                anchors.verticalCenter: parent.verticalCenter
            }

            DesktopText {
                text: root.songs.length > 0 ? String(root.songs.length) : ""
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                anchors.verticalCenter: parent.verticalCenter
            }

            DesktopText {
                visible: root.playbackError.length > 0
                text: root.playbackError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                anchors.verticalCenter: parent.verticalCenter
            }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 280)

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
                    text: root.songsError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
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
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            ListView {
                id: songsList
                objectName: "columnBrowserSongs"
                anchors.fill: parent
                visible: !root.songsLoading && root.songsError.length === 0
                clip: true
                spacing: 2
                model: root.songs
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: MusicTrackRow {
                    readonly property int songIndex: index
                    objectName: "columnBrowserSong-" + index
                    width: songsList.width
                    songData: modelData || ({})
                    api: root.api
                    controller: root.controller
                    router: root.router
                    auth: root.auth
                    numberText: String(index + 1)
                    title: String(modelData.title || "Unknown")
                    subtitle: [modelData.artistName, modelData.albumName].filter(function(value) {
                        return value !== undefined && value !== null && String(value).length > 0;
                    }).join(" · ")
                    durationText: player.formatDuration(modelData.length !== undefined ? modelData.length : modelData.duration)
                    available: modelData.available !== false
                    badgeText: modelData.available === false ? "Unavailable" : ""
                    showAdd: true
                    showDetails: true
                    onActivated: root.playSong(songIndex)
                    onAddRequested: root.openAddDialog(songIndex)
                    onDetailsRequested: root.openSongDetails(songIndex)
                }
            }
        }
    }
}
