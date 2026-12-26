pragma Singleton
import QtQuick

/**
 * The songs that the pointer carries from a list to a place that takes them. The shell gives the `label` that goes with
 * the pointer; without one nothing can be dragged. A place is a `DropArea` with the key "songs", and reads `songs` here
 * when they are dropped on it.
 */
QtObject {
    id: root
    property Item label: null
    property bool active: false
    property var songs: []
    /** What the label says: the title of one song, or how many they are. */
    property string text: ""
    /** The `MusicSongSelection` of the list they come from. */
    property var origin: null
    /** Where the pointer is in the window. */
    property point position: Qt.point(0, 0)
    /** Too little to see. */
    property real nudge: 0

    /** False when they cannot be dragged. */
    function begin(songs, text, origin, position) {
        if (root.label === null || root.active || songs.length === 0) return false;
        root.songs = songs;
        root.text = text;
        root.origin = origin;
        root.position = position;
        root.active = true;
        return true;
    }

    function moveTo(position) {
        if (root.active) root.position = position;
    }

    /** For a list that scrolls under a resting pointer: Qt Quick looks for the place under it only when the label moves. */
    function placesMoved() { root.nudge = root.nudge === 0 ? 0.01 : 0; }

    /** The place under the pointer takes the songs before this returns. */
    function drop() {
        if (!root.active) return;
        root.label.Drag.drop();
        root.end();
    }

    function cancel() {
        if (!root.active) return;
        root.label.Drag.cancel();
        root.end();
    }

    function end() {
        root.active = false;
        root.origin = null;
        root.songs = [];
    }
}
