import QtQuick
import Baander.Desktop.Components

/**
 * Plays what a page of the TV mode names. The client core turns it into the tracks of a queue, as its operation
 * `music.tracks` describes.
 */
QtObject {
    id: root
    /** The client core's names for the member who listens. */
    property var client: null
    property var queue: null
    /** The songs are being read, which takes a while for an artist with many. */
    readonly property bool busy: root.actions.busy

    signal started()
    /** Why it did not start, or what of it is missing. */
    signal told(string text)

    readonly property ClientActions actions: ClientActions { client: root.client }

    function play(wanted) {
        root.actions.call("music.tracks", wanted, answer => {
            // Something else was played meanwhile.
            if (answer.code === "overtaken") return;
            if (!answer.ok) return root.told(answer.error);
            const music = answer.value;
            if (!root.queue || root.queue.startPlaylist(music.sourceId, music.name, music.tracks, music.index) === false) {
                return root.told("Playback could not be started.");
            }
            if (music.notice) root.told(music.notice);
            root.started();
        });
    }
}
