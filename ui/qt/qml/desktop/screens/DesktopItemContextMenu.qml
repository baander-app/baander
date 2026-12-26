import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Right-click menu for music items, shared by the column browser, track rows and cover cards.
 * Mirrors the web song, album and artist menus: playback and queue actions, navigation,
 * playlist submenus, favorites, lyrics and item information. Failed actions show a toast.
 */
Item {
    id: root
    anchors.fill: parent

    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string kind: ""
    property var contextItem: ({})
    /** The `MusicSongSelection` that the menu is about, for the kind `songs`. */
    property var selection: null

    readonly property string itemId: root.stringValue(root.contextItem.publicId)
    readonly property string itemName: root.stringValue(root.contextItem.title || root.contextItem.name || "Unknown")
    readonly property bool available: root.contextItem.available !== false
    /** The album's first artist, or the song's. */
    readonly property string artistId: root.stringValue(root.kind === "album" && root.contextItem.artists && root.contextItem.artists.length > 0
        ? root.contextItem.artists[0].publicId : root.contextItem.artistId)
    readonly property string albumId: root.stringValue(root.contextItem.albumId || root.contextItem.albumPublicId)

    property bool favoriteKnown: false
    property bool favorite: false
    property bool favoriteBusy: false
    property bool favoriteError: false
    property int favoriteGeneration: 0
    /** Those that take songs. */
    property var playlists: []
    property bool playlistsLoading: false
    property string playlistsError: ""
    property int playlistsGeneration: 0

    property var menuModel: []

    readonly property alias menu: menuPopup
    readonly property alias addDialog: addDialog
    readonly property alias lyricsDialog: lyricsDialog
    readonly property alias party: partyHelper
    readonly property alias player: player
    readonly property bool busy: actions.busy || player.actions.busy

    function stringValue(value) {
        return value === undefined || value === null ? "" : String(value);
    }

    function favoriteLabel() {
        if (root.favoriteError) return "Favorite status unavailable";
        if (root.favoriteKnown && root.favorite) return "Remove from Favorites";
        return "Add to Favorites";
    }

    function favoriteEnabled() {
        return root.favoriteKnown && !root.favoriteBusy && !root.favoriteError;
    }

    function pushDetails(entries) {
        entries.push({ id: "info", label: "Get Info", shortcut: "I" });
        if (root.auth && root.auth.isAdmin === true) entries.push({ id: "edit", label: "Edit Metadata" });
        entries.push({ id: "copyTitle", label: "Copy Title" });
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
        if (k === "songs") {
            const playable = root.selection.playable;
            entries.push({ id: "play", label: "Play", enabled: playable });
            entries.push({ id: "playNext", label: "Play Next", enabled: playable });
            entries.push({ id: "playLast", label: "Play Last", enabled: playable });
            entries.push({ separator: true });
            entries.push({ id: "addToPlaylist", label: "Add to Playlist", submenu: playlistSubmenu() });
            entries.push(root.selection.favorites ? { id: "removeFavorites", label: "Remove from Favorites" }
                                                  : { id: "addFavorites", label: "Add to Favorites" });
            if (root.selection.removable) entries.push({ id: "removeSongs", label: "Remove from Playlist", shortcut: "Del" });
            return entries;
        }
        if (k === "song") {
            entries.push({ id: "play", label: "Play", shortcut: "Space", enabled: root.available });
            entries.push({ id: "playNext", label: "Play Next", enabled: root.available });
            entries.push({ id: "playLast", label: "Play Last", enabled: root.available });
            entries.push({ separator: true });
            if (!root.showsSongPage()) entries.push({ id: "goToSong", label: "Go to Song" });
            if (root.albumId.length > 0) entries.push({ id: "goToAlbum", label: "Go to Album" });
            if (root.artistId.length > 0) entries.push({ id: "goToArtist", label: "Go to Artist" });
            entries.push({ separator: true });
            entries.push({ id: "addToPlaylist", label: "Add to Playlist", submenu: playlistSubmenu() });
            entries.push({ id: "addToQueue", label: "Add to Queue", enabled: root.available });
            const songParty = partyHelper.menuEntries();
            for (let i = 0; i < songParty.length; ++i) entries.push(songParty[i]);
            entries.push({ separator: true });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ id: "lyrics", label: "Lyrics", shortcut: "L" });
            entries.push({ separator: true });
            root.pushDetails(entries);
            return entries;
        }
        if (k === "album") {
            entries.push({ id: "playAll", label: "Play All" });
            entries.push({ id: "shuffleAll", label: "Shuffle All" });
            entries.push({ id: "playNext", label: "Play Next" });
            entries.push({ id: "playLast", label: "Play Last" });
            const albumParty = partyHelper.menuEntries();
            for (let i = 0; i < albumParty.length; ++i) entries.push(albumParty[i]);
            if (root.artistId.length > 0) {
                entries.push({ separator: true });
                entries.push({ id: "goToArtist", label: "Go to Artist" });
            }
            entries.push({ separator: true });
            entries.push({ id: "addToPlaylist", label: "Add to Playlist", submenu: playlistSubmenu() });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ separator: true });
            root.pushDetails(entries);
            if (root.auth && root.auth.isAdmin === true) entries.push({ id: "duplicates", label: "Find Duplicates…" });
            return entries;
        }
        if (k === "artist") {
            entries.push({ id: "shuffleAll", label: "Shuffle All Songs" });
            entries.push({ id: "playAll", label: "Play All Albums" });
            entries.push({ separator: true });
            entries.push({ id: "favorite", label: favoriteLabel(), enabled: favoriteEnabled() });
            entries.push({ separator: true });
            root.pushDetails(entries);
            return entries;
        }
        return entries;
    }

    function refreshModel() {
        root.menuModel = root.buildModel();
    }

    function openForSelection(x, y, selection) {
        root.kind = "songs";
        root.selection = selection;
        root.contextItem = { publicId: "selection", title: selection.text };
        partyHelper.prepare("", "", false);
        root.refreshModel();
        menu.showAt(x, y);
        root.loadPlaylists();
    }

    function triggerForSelection(id) {
        const selection = root.selection;
        const songs = selection.songs();
        if (id === "play") MusicSongActions.play(selection, songs);
        else if (id === "playNext" || id === "playLast") MusicSongActions.queue(selection, songs, id === "playNext" ? "next" : "last");
        else if (id === "addFavorites" || id === "removeFavorites") MusicSongActions.setFavorite(selection, songs, id === "addFavorites");
        else if (id === "removeSongs") selection.remove();
        else if (id === "choosePlaylist") selection.choosePlaylist();
        else if (id.indexOf("playlist:") === 0) MusicSongActions.addToPlaylist(selection, id.slice("playlist:".length), songs);
    }

    function openFor(x, y, itemKind, item) {
        root.kind = stringValue(itemKind);
        root.contextItem = item && typeof item === "object" ? item : ({});
        root.favoriteKnown = false;
        root.favorite = false;
        root.favoriteBusy = false;
        root.favoriteError = false;
        root.favoriteGeneration += 1;
        const partyType = root.kind === "song" || root.kind === "album" ? root.kind : "";
        partyHelper.prepare(partyType, partyType.length > 0 ? root.itemId : "", partyType === "song" && !root.available);
        if (root.kind.length === 0 || root.itemId.length === 0) return;
        root.refreshModel();
        menu.showAt(x, y);
        root.loadFavorite();
        if (root.kind === "song" || root.kind === "album") root.loadPlaylists();
    }

    function loadFavorite() {
        const generation = ++root.favoriteGeneration;
        actions.call("favorites.state", { kind: root.kind, publicId: root.itemId }, answer => {
            if (generation !== root.favoriteGeneration) return;
            root.favoriteError = !answer.ok;
            root.favoriteKnown = answer.ok;
            root.favorite = answer.ok && answer.value.value.favorite === true;
            root.refreshModel();
        });
    }

    function toggleFavorite() {
        if (!root.favoriteEnabled()) return;
        const generation = ++root.favoriteGeneration;
        root.favoriteBusy = true;
        root.refreshModel();
        actions.call("favorites.set", { kind: root.kind, publicId: root.itemId, favorite: !root.favorite }, answer => {
            if (!answer.ok) DesktopToasts.error(answer.error);
            // The menu may show another item by now.
            if (generation !== root.favoriteGeneration) return;
            root.favoriteBusy = false;
            if (answer.ok) root.favorite = answer.value.favorite;
            root.refreshModel();
        });
    }

    function loadPlaylists() {
        const generation = ++root.playlistsGeneration;
        root.playlistsLoading = true;
        root.playlists = [];
        root.playlistsError = "";
        root.refreshModel();
        const viewer = root.auth ? root.stringValue(root.auth.publicId) : "";
        actions.call("library.playlists", { viewer: viewer, all: true }, answer => {
            if (generation !== root.playlistsGeneration) return;
            root.playlistsLoading = false;
            root.playlistsError = answer.error;
            root.playlists = answer.ok ? answer.value.rows.filter(playlist => playlist.takesSongs) : [];
            root.refreshModel();
        });
    }

    /** Plays an item without its menu, as a double click on its card or row does. */
    function play(itemKind, item, shuffle) {
        root.kind = itemKind;
        root.contextItem = item;
        root.playItem(shuffle === true);
    }

    function playItem(shuffle) {
        player.play({ kind: root.kind, item: root.contextItem, shuffle: shuffle });
    }

    function queueItem(afterCurrent) {
        player.queue({ kind: root.kind, item: root.contextItem }, afterCurrent ? "next" : "last");
    }

    /** Calls back with the public IDs of the album's songs. A failed read or an empty album shows a toast instead. */
    function fetchAlbumSongs(callback) {
        const known = root.contextItem.songs || [];
        if (known.length > 0) {
            callback(known.map(song => song.publicId));
            return;
        }
        actions.call("library.album", { publicId: root.itemId }, answer => {
            const songs = answer.ok ? answer.value.value.songs : [];
            if (songs.length > 0) callback(songs.map(song => song.publicId));
            else DesktopToasts.error(answer.ok ? "This album has no songs." : answer.error);
        });
    }

    function addToPlaylist(playlistId, songIds) {
        MusicSongActions.addToPlaylist(root, playlistId, songIds.map(id => ({ publicId: id })));
    }

    function choosePlaylist() {
        const name = root.itemName;
        if (root.kind === "album") root.fetchAlbumSongs(songIds => addDialog.openFor(songIds, name));
        else if (root.itemId.length > 0) addDialog.openFor(root.itemId, name);
    }

    function showsSongPage() {
        return root.router !== null && root.router.path === "/music/songs/" + encodeURIComponent(root.itemId);
    }

    function openPage(path, publicId) {
        if (root.router && publicId.length > 0) root.router.navigate(path + encodeURIComponent(publicId));
    }

    function trigger(id) {
        if (root.kind === "songs") root.triggerForSelection(id);
        else if (id === "play" || id === "playAll") root.playItem(false);
        else if (id === "shuffleAll") root.playItem(true);
        else if (id === "playNext") root.queueItem(true);
        else if (id === "playLast" || id === "addToQueue") root.queueItem(false);
        else if (id === "goToSong") root.openPage("/music/songs/", root.itemId);
        else if (id === "goToAlbum") root.openPage("/music/albums/", root.albumId);
        else if (id === "goToArtist") root.openPage("/music/artists/", root.artistId);
        else if (id === "favorite") root.toggleFavorite();
        else if (id === "lyrics") lyricsDialog.openFor(root.contextItem);
        else if (id === "info") DesktopSelection.select(root.kind, root.itemId);
        else if (id === "copyTitle") DesktopClipboard.copy(root.itemName);
        else if (id === "edit") DesktopSelection.edit(root.kind, root.itemId);
        else if (id === "duplicates") {
            if (root.router) root.router.navigate("/admin/library?tab=duplicates&album=" + encodeURIComponent(root.itemId));
        } else if (id === "choosePlaylist") root.choosePlaylist();
        else if (id.indexOf("party") === 0) partyHelper.trigger(id);
        else if (id.indexOf("playlist:") === 0) {
            const playlistId = id.slice("playlist:".length);
            if (root.kind === "album") root.fetchAlbumSongs(songIds => root.addToPlaylist(playlistId, songIds));
            else root.addToPlaylist(playlistId, [root.itemId]);
        }
    }

    ClientActions {
        id: actions
        client: root.client
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    DesktopPartyActions {
        id: partyHelper
        client: root.client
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
        accessibleName: root.itemName
        model: root.menuModel
        onTriggered: function(id) { root.trigger(id); }
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        objectName: "itemContextAddPlaylistDialog"
        client: root.client
        auth: root.auth
    }

    MusicLyricsDialog {
        id: lyricsDialog
        objectName: "itemContextLyricsDialog"
        client: root.client
        auth: root.auth
        controller: root.controller
    }
}
