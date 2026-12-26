import QtQuick
import Baander.Desktop.Components

/**
 * The selected songs of a list and the keys that select. The rows of the list take it as their `selection`, and a
 * `MusicSelectionBar` offers what can be done with several.
 */
Item {
    id: root
    /** The songs of the list, or entries that have theirs in `songField`. */
    property alias items: rowSelection.items
    property string songField: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    /** The playlist whose songs the list shows, as its page has it, or null. */
    property var playlist: null
    /** The list shows the favorites, and offers to take songs out of them. */
    property bool favorites: false
    /** Brings the row at an index into view and returns it, for the keys. */
    property var rowAt: index => null

    readonly property alias rows: rowSelection
    readonly property bool several: rowSelection.count > 1
    readonly property bool removable: root.playlist !== null && root.playlist.mayEditSongs === true
    /** "5 songs" */
    property string count: ""
    /** "5 songs · 21 min" */
    property string text: ""
    property bool playable: false
    readonly property alias addDialog: addDialog

    function songs() {
        return root.songField.length > 0 ? rowSelection.chosen.map(entry => entry[root.songField]) : rowSelection.chosen;
    }

    function choosePlaylist() { addDialog.openFor(MusicSongActions.idsOf(root.songs()), root.count); }

    function remove() {
        if (root.removable && rowSelection.count > 0) MusicSongActions.removeFromPlaylist(root, root.playlist, root.songs());
    }

    /** Selects with a click on the row `key`. False when the click only changed what is selected with it. */
    function click(key, modifiers) {
        if (modifiers & Qt.ShiftModifier) rowSelection.extendTo(key, (modifiers & Qt.ControlModifier) !== 0);
        else if (modifiers & Qt.ControlModifier) rowSelection.toggle(key);
        else {
            rowSelection.select(key);
            return true;
        }
        return false;
    }

    /** Takes a key that the focused row `key` got, if it selects. */
    function takesKey(event, key) {
        const modifiers = event.modifiers & ~Qt.KeypadModifier;
        if (modifiers === Qt.ShiftModifier && (event.key === Qt.Key_Up || event.key === Qt.Key_Down)) {
            const row = root.rowAt(rowSelection.extendBy(event.key === Qt.Key_Up ? -1 : 1, key));
            if (row) DesktopKeys.reveal.focusByTab(row, Qt.TabFocusReason);
        } else if (modifiers === Qt.ControlModifier && event.key === Qt.Key_A) rowSelection.selectAll();
        else if (modifiers === Qt.ControlModifier && event.key === Qt.Key_Space) rowSelection.toggle(key);
        else if (modifiers === Qt.NoModifier && event.key === Qt.Key_Escape && rowSelection.count > 0) rowSelection.clear();
        else if (modifiers === Qt.NoModifier && event.key === Qt.Key_Delete && root.removable) {
            // A held key would go on with the songs behind them.
            if (!event.isAutoRepeat) {
                if (!rowSelection.holds(key)) rowSelection.select(key);
                root.remove();
            }
        } else return false;
        event.accepted = true;
        return true;
    }

    /** Begins to drag the row `key`, and all selected ones with it when it is one of them. */
    function drag(key, position) {
        if (!rowSelection.holds(key)) rowSelection.select(key);
        const songs = root.songs();
        return DesktopSongDrag.begin(songs, songs.length === 1 ? String(songs[0].title || "Unknown") : root.count, root, position);
    }

    function describe() {
        // `several` follows a moment later.
        if (rowSelection.count < 2) return;
        // The length of thousands of songs, without the rest of them.
        const lengths = root.songs().map(song => ({ length: song.length, available: song.available }));
        facts.call("music.describeSongs", { songs: lengths }, answer => {
            if (!answer.ok) return;
            root.count = answer.value.count;
            root.text = answer.value.text;
            root.playable = answer.value.playable;
        });
    }

    DesktopRowSelection {
        id: rowSelection
        onChanged: root.describe()
    }

    ClientActions { id: facts; client: root.client }

    MusicAddToPlaylistDialog {
        id: addDialog
        objectName: "selectionAddPlaylistDialog"
        client: root.client
        auth: root.auth
    }
}
