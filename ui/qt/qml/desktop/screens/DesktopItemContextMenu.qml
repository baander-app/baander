import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Right-click menu for music items, shared by the column browser, track rows and cover cards.
 * Mirrors the web song, album and artist menus: playback and queue actions, navigation,
 * playlist submenus, favorites, lyrics and item information.
 */
Item {
    id: root
    anchors.fill: parent

    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string kind: ""
    property var contextItem: ({})
    property string artworkUrl: ""
    property string albumNameFallback: ""
    property string artistNameFallback: ""
    property string albumLanguage: ""

    property string lastError: ""
    property string favoriteLabelText: "Add to Favorites"
    property bool favoriteKnown: false
    property bool favorite: false
    property bool favoriteBusy: false
    property bool favoriteError: false
    property int favoriteGeneration: 0
    property var playlists: []
    property bool playlistsLoaded: false
    property bool playlistsLoading: false
    property string playlistsError: ""
    property int playlistsGeneration: 0
    property string infoMessage: ""
    property bool addBusy: false

    property var menuModel: []

    readonly property alias menu: menuPopup
    readonly property alias addDialog: addDialog
    readonly property alias lyricsDialog: lyricsDialog
    readonly property alias infoDialog: infoDialog
    readonly property alias party: partyHelper

    function hostItem() {
        if (root.Window.window && root.Window.window.contentItem) return root.Window.window.contentItem;
        return root.parent ? root.parent : root;
    }

    function stringValue(value) {
        return value === undefined || value === null ? "" : String(value);
    }

    function firstArtist(album) {
        const artists = album && Array.isArray(album.artists) ? album.artists : [];
        if (artists.length === 0 || !artists[0]) return ({ name: "", publicId: "" });
        return {
            name: stringValue(artists[0].name || artists[0]),
            publicId: stringValue(artists[0].publicId)
        };
    }

    function artworkOf(item) {
        if (root.artworkUrl.length > 0) return root.artworkUrl;
        const cover = item && item.coverImage;
        if (cover && cover.url) return String(cover.url);
        return stringValue(item && (item.artworkUrl || item.posterUrl));
    }

    function songData() {
        const raw = root.contextItem || ({});
        return {
            publicId: stringValue(raw.publicId || raw.songId || raw.songPublicId),
            title: stringValue(raw.title || raw.songTitle || "Unknown"),
            artistName: stringValue(raw.artistName || root.artistNameFallback),
            albumName: stringValue(raw.albumName || root.albumNameFallback),
            albumId: stringValue(raw.albumId || raw.albumPublicId),
            artistId: stringValue(raw.artistId || raw.artistPublicId),
            albumLanguage: stringValue(raw.albumLanguage || root.albumLanguage),
            length: Number(raw.length !== undefined ? raw.length : (raw.duration !== undefined ? raw.duration : 0)) || 0,
            available: raw.available !== false && raw.songAvailable !== false,
            artworkUrl: artworkOf(raw)
        };
    }

    function albumData() {
        const raw = root.contextItem || ({});
        const artist = firstArtist(raw);
        return {
            publicId: stringValue(raw.publicId),
            title: stringValue(raw.title || "Untitled"),
            artistName: artist.name.length > 0 ? artist.name : stringValue(raw.artistName || root.artistNameFallback),
            artistId: artist.publicId.length > 0 ? artist.publicId : stringValue(raw.artistId || raw.artistPublicId),
            year: raw.year,
            type: stringValue(raw.type),
            language: stringValue(raw.language),
            artworkUrl: artworkOf(raw),
            songs: Array.isArray(raw.songs) ? raw.songs : []
        };
    }

    function artistData() {
        const raw = root.contextItem || ({});
        return {
            publicId: stringValue(raw.publicId),
            name: stringValue(raw.name || raw.title || "Artist"),
            country: stringValue(raw.country),
            type: stringValue(raw.type),
            disambiguation: stringValue(raw.disambiguation),
            artworkUrl: artworkOf(raw)
        };
    }

    function favoritesPlural(kind) {
        if (kind === "song") return "songs";
        if (kind === "album") return "albums";
        if (kind === "artist") return "artists";
        if (kind === "movie") return "movies";
        return "";
    }

    function favoriteId(kind) {
        if (kind === "song") return songData().publicId;
        if (kind === "album") return albumData().publicId;
        if (kind === "artist") return artistData().publicId;
        return "";
    }

    function favoriteLabel() {
        if (root.favoriteError) return "Favorite status unavailable";
        if (root.favoriteKnown && root.favorite) return "Remove from Favorites";
        return "Add to Favorites";
    }

    function favoriteEnabled() {
        return favoriteId(root.kind).length > 0 && root.favoriteKnown && !root.favoriteBusy && !root.favoriteError;
    }

    function playlistSubmenu() {
        const entries = [];
        if (root.playlistsLoading) {
            entries.push({ id: "__playlist_loading", label: "Loading playlists…", enabled: false });
        } else if (root.playlistsError.length > 0) {
            entries.push({ id: "__playlist_error", label: "Playlists unavailable", enabled: false });
        } else {
            for (let i = 0; i < root.playlists.length; ++i) {
                const playlist = root.playlists[i] || ({});
                const id = stringValue(playlist.publicId);
                if (id.length === 0) continue;
                entries.push({ id: "playlist:" + id, label: stringValue(playlist.name || "Playlist") });
            }
        }
        if (entries.length > 0) entries.push({ separator: true });
        entries.push({ id: "choosePlaylist", label: "Choose Playlist…" });
        return entries;
    }

    function buildModel() {
        const k = root.kind;
        const entries = [];
        if (k === "song") {
            const song = songData();
            const available = song.available;
            entries.push({ id: "play", label: "Play", shortcut: "", enabled: available });
            entries.push({ id: "playNext", label: "Play Next", enabled: available });
            entries.push({ id: "playLast", label: "Play Last", enabled: available });
            entries.push({ separator: true });
            if (song.albumId.length > 0) entries.push({ id: "goToAlbum", label: "Go to Album" });
            if (song.artistId.length > 0) entries.push({ id: "goToArtist", label: "Go to Artist" });
            if (entries.length > 0 && entries[entries.length - 1].separator !== true) entries.push({ separator: true });
            entries.push({ id: "addToPlaylist", label: "Add to Playlist", submenu: playlistSubmenu() });
            entries.push({ id: "addToQueue", label: "Add to Queue", enabled: available });
            const songParty = partyHelper.menuEntries();
            for (let i = 0; i < songParty.length; ++i) entries.push(songParty[i]);
            entries.push({ separator: true });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ id: "lyrics", label: "Lyrics" });
            entries.push({ separator: true });
            entries.push({ id: "info", label: "Get Info" });
            return entries;
        }
        if (k === "album") {
            const album = albumData();
            entries.push({ id: "playAll", label: "Play All" });
            entries.push({ id: "shuffleAll", label: "Shuffle All" });
            entries.push({ id: "playNext", label: "Play Next" });
            entries.push({ id: "playLast", label: "Play Last" });
            const albumParty = partyHelper.menuEntries();
            for (let i = 0; i < albumParty.length; ++i) entries.push(albumParty[i]);
            if (album.artistId.length > 0) {
                entries.push({ separator: true });
                entries.push({ id: "goToArtist", label: "Go to Artist" });
            }
            entries.push({ separator: true });
            entries.push({ id: "addToPlaylist", label: "Add to Playlist", submenu: playlistSubmenu() });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ separator: true });
            entries.push({ id: "info", label: "Get Info" });
            return entries;
        }
        if (k === "artist") {
            entries.push({ id: "shuffleAll", label: "Shuffle All Songs" });
            entries.push({ id: "playAll", label: "Play All Albums" });
            entries.push({ separator: true });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ separator: true });
            entries.push({ id: "info", label: "Get Info" });
            return entries;
        }
        return entries;
    }

    function refreshModel() {
        root.menuModel = root.buildModel();
    }

    function openFor(x, y, itemKind, item) {
        root.kind = stringValue(itemKind);
        root.contextItem = item && typeof item === "object" ? item : ({});
        root.lastError = "";
        root.favoriteKnown = false;
        root.favorite = false;
        root.favoriteBusy = false;
        root.favoriteError = false;
        root.favoriteLabelText = "Add to Favorites";
        root.favoriteGeneration += 1;
        root.playlists = [];
        root.playlistsLoaded = false;
        root.playlistsLoading = false;
        root.playlistsError = "";
        root.playlistsGeneration += 1;
        root.infoMessage = "";
        const partyType = root.kind === "song" ? "song" : (root.kind === "album" ? "album" : "");
        let partyId = "";
        let partyUnavailable = false;
        if (partyType === "song") {
            const song = songData();
            partyId = song.publicId;
            partyUnavailable = !song.available;
        } else if (partyType === "album") {
            partyId = albumData().publicId;
        }
        partyHelper.prepare(partyType, partyId, partyUnavailable);
        if (root.kind.length === 0 || favoriteId(root.kind).length === 0) return;
        root.refreshModel();
        menu.showAt(x, y);
        root.loadFavorite();
        if (root.kind === "song" || root.kind === "album") root.loadPlaylists();
    }

    function loadFavorite() {
        const id = favoriteId(root.kind);
        const plural = favoritesPlural(root.kind);
        if (id.length === 0 || plural.length === 0 || !root.api) {
            root.favoriteError = true;
            root.refreshModel();
            return;
        }
        const generation = ++root.favoriteGeneration;
        const queryKey = root.kind === "song" ? "songIds" : (root.kind === "album" ? "albumIds" : "artistIds");
        const query = {};
        query[queryKey] = id;
        helper.get("/api/user/" + plural + "/loved/state", query, function(response) {
            if (generation !== root.favoriteGeneration) return;
            if (!helper.ok(response)) {
                root.favoriteKnown = false;
                root.favoriteError = true;
                root.refreshModel();
                return;
            }
            const data = helper.payload(response) || ({});
            root.favorite = data[id] === true;
            root.favoriteKnown = true;
            root.favoriteError = false;
            root.refreshModel();
        });
    }

    function toggleFavorite() {
        const id = favoriteId(root.kind);
        const plural = favoritesPlural(root.kind);
        if (id.length === 0 || plural.length === 0 || root.favoriteBusy || !root.favoriteKnown) return;
        const target = !root.favorite;
        const path = "/api/user/" + plural + "/loved/" + encodeURIComponent(id);
        const generation = ++root.favoriteGeneration;
        root.favoriteBusy = true;
        root.lastError = "";
        root.refreshModel();
        const finish = function(response) {
            if (generation !== root.favoriteGeneration) return;
            root.favoriteBusy = false;
            if (!helper.ok(response)) {
                root.lastError = helper.errorMessage(response, "Could not update Favorites. Try again.");
                root.refreshModel();
                return;
            }
            root.favorite = target;
            root.favoriteKnown = true;
            root.refreshModel();
        };
        if (target) helper.put(path, {}, finish);
        else helper.remove(path, finish);
    }

    function loadPlaylists() {
        if (!root.api) {
            root.playlistsError = "Playlists are not available.";
            root.refreshModel();
            return;
        }
        const generation = ++root.playlistsGeneration;
        root.playlistsLoading = true;
        root.playlistsLoaded = false;
        root.playlists = [];
        root.playlistsError = "";
        root.refreshModel();
        root.fetchPlaylistPage(generation, 0, []);
    }

    function fetchPlaylistPage(generation, offset, rows) {
        helper.get("/api/playlists/", { limit: 100, offset: offset }, function(response) {
            if (generation !== root.playlistsGeneration) return;
            if (!helper.ok(response)) {
                root.playlistsLoading = false;
                root.playlistsError = helper.errorMessage(response, "Could not load playlists.");
                root.refreshModel();
                return;
            }
            const page = helper.arrayOf(helper.payload(response));
            const combined = rows.concat(page);
            const meta = helper.meta(response);
            const total = meta.total !== undefined ? Number(meta.total) : combined.length;
            if (page.length >= 100 && combined.length < total) {
                root.fetchPlaylistPage(generation, combined.length, combined);
                return;
            }
            root.playlists = combined;
            root.playlistsLoading = false;
            root.playlistsLoaded = true;
            root.playlistsError = "";
            root.refreshModel();
        });
    }

    function albumExtras(album) {
        return {
            artworkUrl: album.artworkUrl,
            albumName: album.title,
            albumId: album.publicId,
            albumLanguage: album.language,
            artistName: album.artistName
        };
    }

    function songExtras(song) {
        return {
            artworkUrl: song.artworkUrl,
            albumName: song.albumName,
            albumId: song.albumId,
            albumLanguage: song.albumLanguage,
            artistName: song.artistName
        };
    }

    function availableTracks(songs, extras) {
        const list = Array.isArray(songs) ? songs : [];
        const tracks = [];
        for (let i = 0; i < list.length; ++i) {
            const track = player.trackFromSong(list[i], extras || {});
            if (track.publicId.length > 0 && track.available !== false) tracks.push(track);
        }
        return tracks;
    }

    function queueTracks(tracks, mode) {
        if (!root.controller || !root.controller.musicEngine || tracks.length === 0) return false;
        const engine = root.controller.musicEngine;
        if (mode === "next" && typeof engine.insertAfterCurrent === "function") {
            return engine.insertAfterCurrent(tracks);
        }
        if (mode === "last" && typeof engine.addToQueue === "function") {
            return engine.addToQueue(tracks);
        }
        return false;
    }

    function playSong() {
        const song = songData();
        if (!song.available) return;
        if (!player.playTrack(song, songExtras(song))) root.lastError = player.lastError;
    }

    function queueSong(mode) {
        const song = songData();
        if (!song.available) return;
        root.queueTracks([player.trackFromSong(song, songExtras(song))], mode);
    }

    function fetchAlbumSongs(callback) {
        const album = albumData();
        if (album.songs.length > 0) {
            callback(album.songs);
            return;
        }
        if (!root.api || album.publicId.length === 0) {
            callback([]);
            return;
        }
        helper.get("/api/albums/" + encodeURIComponent(album.publicId), null, function(response) {
            if (!helper.ok(response)) {
                root.lastError = helper.errorMessage(response, "Failed to load album.");
                callback([]);
                return;
            }
            const data = helper.payload(response) || ({});
            callback(Array.isArray(data.songs) ? data.songs : []);
        });
    }

    function playAlbum(shuffle) {
        const album = albumData();
        root.fetchAlbumSongs(function(songs) {
            if (!player.playAll(album.publicId, album.title, songs, albumExtras(album), shuffle)) {
                root.lastError = player.lastError;
            }
        });
    }

    function queueAlbum(mode) {
        const album = albumData();
        root.fetchAlbumSongs(function(songs) {
            root.queueTracks(availableTracks(songs, albumExtras(album)), mode);
        });
    }

    function addAlbumToPlaylist(playlistId) {
        const album = albumData();
        root.fetchAlbumSongs(function(songs) {
            const ids = [];
            for (let i = 0; i < songs.length; ++i) {
                if (songs[i] && songs[i].publicId) ids.push(String(songs[i].publicId));
            }
            root.postSongsToPlaylist(playlistId, ids, 0);
        });
    }

    function postSongsToPlaylist(playlistId, ids, index) {
        if (index >= ids.length) {
            root.addBusy = false;
            return;
        }
        if (!root.api) {
            root.addBusy = false;
            return;
        }
        root.addBusy = true;
        helper.post("/api/playlists/" + encodeURIComponent(playlistId) + "/songs",
                    { songId: ids[index] }, function(response) {
            if (!helper.ok(response)) {
                root.addBusy = false;
                root.lastError = helper.errorMessage(response, "Failed to add song to playlist.");
                return;
            }
            if (index + 1 >= ids.length) root.addBusy = false;
            root.postSongsToPlaylist(playlistId, ids, index + 1);
        });
    }

    function addSongToPlaylist(playlistId) {
        const song = songData();
        if (!root.api || song.publicId.length === 0) return;
        root.addBusy = true;
        helper.post("/api/playlists/" + encodeURIComponent(playlistId) + "/songs",
                    { songId: song.publicId }, function(response) {
            root.addBusy = false;
            if (!helper.ok(response)) root.lastError = helper.errorMessage(response, "Failed to add song to playlist.");
        });
    }

    function fetchArtistSongs(artist, callback) {
        const rows = [];
        if (!root.api || artist.publicId.length === 0) {
            callback(rows);
            return;
        }
        const next = function(cursor, pages) {
            if (pages >= 100 || artist.publicId.length === 0) {
                callback(rows);
                return;
            }
            const query = { artistId: artist.publicId, limit: 100 };
            if (cursor.length > 0) query.cursor = cursor;
            helper.get("/api/songs/", query, function(response) {
                if (!helper.ok(response)) {
                    root.lastError = helper.errorMessage(response, "The artist's songs could not be loaded.");
                    callback(rows);
                    return;
                }
                const raw = helper.arrayOf(helper.payload(response));
                for (let i = 0; i < raw.length; ++i) rows.push(raw[i]);
                const meta = helper.meta(response);
                const nextCursor = meta.next_cursor ? String(meta.next_cursor) : "";
                if (meta.has_next_page === true && nextCursor.length > 0 && nextCursor !== cursor) {
                    next(nextCursor, pages + 1);
                    return;
                }
                callback(rows);
            });
        };
        next("", 0);
    }

    function playArtist(shuffle) {
        const artist = artistData();
        root.fetchArtistSongs(artist, function(songs) {
            if (!player.playAll(artist.publicId, artist.name, songs, { artistName: artist.name, artworkUrl: artist.artworkUrl }, shuffle)) {
                root.lastError = player.lastError;
            }
        });
    }

    function choosePlaylist() {
        if (root.kind === "album") {
            const album = albumData();
            root.fetchAlbumSongs(function(songs) {
                if (songs.length === 0) return;
                const first = songs[0];
                addDialog.openFor(String(first.publicId || ""), String(first.title || album.title));
            });
            return;
        }
        const song = songData();
        if (song.publicId.length > 0) addDialog.openFor(song.publicId, song.title);
    }

    function showInfo() {
        root.infoMessage = "";
        if (root.kind === "song") {
            const song = songData();
            root.infoMessage = "Title: " + song.title
                + "\nArtist: " + song.artistName
                + "\nAlbum: " + song.albumName
                + "\nDuration: " + player.formatDuration(song.length)
                + "\nAvailable: " + (song.available ? "Yes" : "No")
                + "\nSong ID: " + song.publicId;
        } else if (root.kind === "album") {
            const album = albumData();
            root.infoMessage = "Title: " + album.title
                + "\nArtist: " + album.artistName
                + "\nYear: " + stringValue(album.year)
                + "\nType: " + album.type
                + "\nLanguage: " + album.language
                + "\nAlbum ID: " + album.publicId;
        } else {
            const artist = artistData();
            root.infoMessage = "Name: " + artist.name
                + "\nType: " + artist.type
                + "\nCountry: " + artist.country
                + "\nDisambiguation: " + artist.disambiguation
                + "\nArtist ID: " + artist.publicId;
        }
        infoDialog.open();
    }

    function trigger(id) {
        if (id === "play") root.playSong();
        else if (id === "playNext") {
            if (root.kind === "album") root.queueAlbum("next");
            else root.queueSong("next");
        } else if (id === "playLast") {
            if (root.kind === "album") root.queueAlbum("last");
            else root.queueSong("last");
        } else if (id === "addToQueue") root.queueSong("last");
        else if (id === "playAll") {
            if (root.kind === "album") root.playAlbum(false);
            else root.playArtist(false);
        } else if (id === "shuffleAll") {
            if (root.kind === "album") root.playAlbum(true);
            else root.playArtist(true);
        } else if (id === "goToAlbum") {
            const song = songData();
            if (root.router && song.albumId.length > 0) root.router.navigate("/music/albums/" + encodeURIComponent(song.albumId));
        } else if (id === "goToArtist") {
            const item = root.kind === "album" ? albumData() : songData();
            const artistId = root.kind === "album" ? item.artistId : item.artistId;
            if (root.router && artistId.length > 0) root.router.navigate("/music/artists/" + encodeURIComponent(artistId));
        } else if (id === "favorite") root.toggleFavorite();
        else if (id === "lyrics") lyricsDialog.openFor(songData());
        else if (id === "info") root.showInfo();
        else if (id === "choosePlaylist") root.choosePlaylist();
        else if (id.indexOf("party") === 0) partyHelper.trigger(id);
        else if (id.indexOf("playlist:") === 0) {
            const playlistId = id.slice("playlist:".length);
            if (root.kind === "album") root.addAlbumToPlaylist(playlistId);
            else root.addSongToPlaylist(playlistId);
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

    DesktopPartyActions {
        id: partyHelper
        api: root.api
        auth: root.auth
        router: root.router
        controller: root.controller
    }

    Connections {
        target: partyHelper
        function onChanged() { root.refreshModel(); }
    }

    DesktopMenu {
        id: menuPopup
        objectName: "itemContextMenu"
        width: 220
        model: root.menuModel
        onTriggered: function(id) { root.trigger(id); }
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        objectName: "itemContextAddPlaylistDialog"
        api: root.api
        host: root.hostItem()
    }

    MusicLyricsDialog {
        id: lyricsDialog
        objectName: "itemContextLyricsDialog"
        api: root.api
        auth: root.auth
        host: root.hostItem()
    }

    DesktopDialog {
        id: infoDialog
        objectName: "itemContextInfoDialog"
        title: "Info"
        message: root.infoMessage
        showCancel: false
        confirmText: "Close"
    }
}
