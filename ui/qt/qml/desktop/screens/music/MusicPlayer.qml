import QtQuick
import Baander.Desktop.Components

/**
 * Plays music, or adds it to the queue. The client core turns what a page names into tracks, as its operation
 * `music.tracks` describes; the page's `controller` plays them.
 */
QtObject {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null

    readonly property ClientActions actions: ClientActions { client: root.client }

    /** Whether the song is the one in the player, on this device or on the one it controls. */
    function isCurrent(songId) {
        const engine = root.controller ? root.controller.musicEngine : null;
        const track = engine ? engine.currentTrack : null;
        return songId.length > 0 && !!track && track.publicId === songId;
    }

    /**
     * Plays an album, artist, song or list. `done` receives why it did not start, or an empty text; without it a toast
     * says so. A play that another one overtakes while its songs are read says nothing.
     */
    function play(wanted, done) {
        root.actions.call("music.tracks", wanted, answer => {
            if (answer.code === "overtaken") return;
            const error = answer.ok ? root.start(answer.value) : answer.error;
            if (done) done(error);
            else if (error.length > 0) DesktopToasts.error(error);
            if (error.length === 0 && answer.value.notice) DesktopToasts.show(answer.value.notice, "info");
        });
    }

    /** Adds the tracks after the current one, or at the end. */
    function queue(wanted, afterCurrent) {
        root.actions.call("music.tracks", Object.assign({ queue: true }, wanted), answer => {
            if (!answer.ok) {
                DesktopToasts.error(answer.error);
                return;
            }
            const engine = root.controller ? root.controller.musicEngine : null;
            const tracks = answer.value.tracks;
            const queued = !!engine && (afterCurrent ? engine.insertAfterCurrent(tracks) : engine.addToQueue(tracks));
            if (!queued) DesktopToasts.error("Could not add to the queue.");
        });
    }

    function start(music) {
        const queue = root.controller ? root.controller.playbackQueue : null;
        if (!queue || typeof queue.startPlaylist !== "function") return "Playback is not available.";
        const started = queue.startPlaylist(music.sourceId, music.name, music.tracks, music.index);
        return started === false ? "Playback could not be started." : "";
    }
}
