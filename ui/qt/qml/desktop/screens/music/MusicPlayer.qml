import QtQuick

/**
 * Music playback entry points over the shared AppController playback contract: the screens
 * fill PlaybackQueue through startPlaylist()/playAt() and report plays to /api/activity/play.
 * Tracks use the field names the queue, MusicEngine and desktop now-playing bar read.
 */
QtObject {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string lastError: ""

    readonly property var playbackQueue: {
        const value = root.controller ? root.controller.playbackQueue : null;
        return value !== undefined ? value : null;
    }

    function numberOrZero(value) {
        const number = Number(value);
        return isFinite(number) && number > 0 ? number : 0;
    }

    function trackFromSong(song, extras) {
        const source = song && typeof song === "object" ? song : {};
        const extra = extras && typeof extras === "object" ? extras : {};
        const artist = String(source.artistName || extra.artistName || "");
        const album = String(source.albumName || extra.albumName || "");
        const albumId = String(source.albumId || source.albumPublicId || extra.albumId || "");
        const length = root.numberOrZero(source.length !== undefined ? source.length : source.duration);
        return {
            kind: "song",
            publicId: String(source.publicId || ""),
            title: String(source.title || "Unknown"),
            artistName: artist,
            albumName: album,
            subtitle: artist.length > 0 ? artist : album,
            albumId: albumId,
            albumPublicId: albumId,
            albumLanguage: String(source.albumLanguage || extra.albumLanguage || ""),
            length: length,
            duration: length,
            artworkUrl: String(extra.artworkUrl || source.artworkUrl || ""),
            available: source.available !== false,
            artistId: String(source.artistId || extra.artistId || ""),
            year: source.year !== undefined ? source.year : extra.year
        };
    }

    function tracksFromSongs(songs, extras) {
        const list = Array.isArray(songs) ? songs : [];
        const tracks = [];
        for (let i = 0; i < list.length; ++i) {
            const track = root.trackFromSong(list[i], extras);
            if (track.publicId.length > 0 && track.available) tracks.push(track);
        }
        return tracks;
    }

    function recordPlay(track) {
        if (!root.api || !track || !track.publicId) return;
        const body = { songId: String(track.publicId) };
        if (track.albumId) body.albumId = String(track.albumId);
        if (typeof root.api.post === "function") root.api.post("/api/activity/play", body, function() {});
    }

    function playTracks(sourceId, name, tracks, startIndex) {
        root.lastError = "";
        const list = Array.isArray(tracks) ? tracks : [];
        if (list.length === 0) {
            root.lastError = "There are no playable songs here.";
            return false;
        }
        const queue = root.playbackQueue;
        if (!queue || typeof queue.startPlaylist !== "function") {
            root.lastError = "Playback is not available.";
            return false;
        }
        const index = Math.max(0, Math.min(list.length - 1, Number(startIndex) || 0));
        const started = queue.startPlaylist(String(sourceId || "music"), String(name || "Music"), list);
        if (started === false) {
            root.lastError = "Playback could not be started.";
            return false;
        }
        if (index > 0 && typeof queue.playAt === "function") queue.playAt(index);
        root.recordPlay(list[index]);
        return true;
    }

    function playAll(sourceId, name, songs, extras, shuffle) {
        const tracks = root.tracksFromSongs(songs, extras);
        if (shuffle === true) {
            for (let i = tracks.length - 1; i > 0; --i) {
                const j = Math.floor(Math.random() * (i + 1));
                const swap = tracks[i];
                tracks[i] = tracks[j];
                tracks[j] = swap;
            }
        }
        return root.playTracks(sourceId, name, tracks, 0);
    }

    function playSongFromList(sourceId, name, songs, songIndex, extras) {
        const list = Array.isArray(songs) ? songs : [];
        if (songIndex < 0 || songIndex >= list.length) {
            root.lastError = "This song cannot be played.";
            return false;
        }
        const selected = list[songIndex];
        if (!selected || !selected.publicId || selected.available === false) {
            root.lastError = "This song cannot be played.";
            return false;
        }
        const tracks = [];
        let startIndex = 0;
        for (let i = 0; i < list.length; ++i) {
            const track = root.trackFromSong(list[i], extras);
            if (track.publicId.length === 0 || !track.available) continue;
            if (i === songIndex) startIndex = tracks.length;
            tracks.push(track);
        }
        if (tracks.length === 0) {
            root.lastError = "This song cannot be played.";
            return false;
        }
        return root.playTracks(sourceId, name, tracks, startIndex);
    }

    function playTrack(song, extras) {
        const track = root.trackFromSong(song, extras);
        if (track.publicId.length === 0 || !track.available) {
            root.lastError = "This song cannot be played.";
            return false;
        }
        return root.playTracks(track.albumId || track.publicId, track.title, [track], 0);
    }

    function formatDuration(seconds) {
        const value = Number(seconds);
        if (!isFinite(value) || value <= 0) return "";
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = function(n) { return n < 10 ? "0" + n : String(n); };
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }
}
