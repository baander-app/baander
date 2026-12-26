pragma Singleton
import QtQuick
import Baander.Desktop.Components

/**
 * What is done with several songs at once: it changes playlists, favorites and the queue, and a toast says how it went,
 * also when the page that asked has gone by then. `from` is what asks, with its `client` and `controller`; it can be gone
 * when an answer comes.
 */
QtObject {
    id: root

    readonly property ClientActions actions: ClientActions {}
    readonly property MusicPlayer player: MusicPlayer {}

    function idsOf(songs) { return Array.from(new Set(songs.map(song => String(song.publicId || "")).filter(id => id.length > 0))); }

    /** Songs whose removal is on its way, as the playlist's ID and theirs. */
    readonly property var leaving: new Set()

    /** Whoever has signed in since waits for nothing. */
    function use(client) {
        if (root.actions.client === client) return;
        root.leaving.clear();
        root.actions.client = client;
    }

    /** `ended` runs also when it failed. */
    function call(client, name, parameters, done, ended) {
        root.use(client);
        root.actions.call(name, parameters, answer => {
            if (ended) ended();
            if (!answer.ok) DesktopToasts.refused(answer);
            else done(answer.value);
        });
    }

    function musicPlayer(from) {
        root.player.client = from.client;
        root.player.controller = from.controller;
        return root.player;
    }

    function play(from, songs) {
        root.musicPlayer(from).play({ kind: "songs", songs: songs, sourceId: "selection", name: "Selected songs" });
    }

    /** `place` is `next`, `last`, or a number: the track of the queue that they go in front of. */
    function queue(from, songs, place) { root.musicPlayer(from).queue({ kind: "songs", songs: songs }, place, true); }

    function addToPlaylist(from, playlistId, songs) {
        root.call(from.client, "playlists.addSongs", { publicId: playlistId, songIds: root.idsOf(songs) },
            value => DesktopToasts.show(value.message, value.added.length > 0 ? "success" : "info"));
    }

    function setFavorite(from, songs, favorite) {
        root.call(from.client, "favorites.setAll", { kind: "song", publicIds: root.idsOf(songs), favorite: favorite },
            value => DesktopToasts.success(value.message));
    }

    /** `playlist` is the one of a page, with all of its songs. A song that is being removed already is left out. */
    function removeFromPlaylist(from, playlist, songs) {
        // The page can have gone when the toast offers to take it back.
        const client = from.client;
        const publicId = playlist.publicId;
        const keyOf = song => publicId + "/" + song;
        root.use(client);
        const wanted = root.idsOf(songs).filter(song => !root.leaving.has(keyOf(song)));
        if (wanted.length === 0) return;
        const order = root.idsOf(playlist.songs);
        wanted.forEach(song => root.leaving.add(keyOf(song)));
        root.call(client, "playlists.removeSongs", { publicId: publicId, songIds: wanted }, value => {
            const undo = () => root.call(client, "playlists.restoreSongs",
                { publicId: publicId, songIds: value.removed, order: order }, back => DesktopToasts.success(back.message));
            if (value.refusal) DesktopToasts.refused({ code: value.refusal.code, error: value.message }, "Undo", undo);
            else DesktopToasts.offer(value.message, "Undo", undo);
        }, () => wanted.forEach(song => root.leaving.delete(keyOf(song))));
    }
}
