import QtQuick

/**
 * The shell's keyboard shortcuts, with the web client's keys but for the volume, which has Ctrl because Up and
 * Down scroll the page. The help overlay lists `groups`, and `handle()` runs the entry that a key event matches.
 * Entries without `key` or `text` are only listed: window-level `Shortcut` items run them, because they also work
 * in a text field.
 *
 * Plain keys arrive as key events that nothing below the shell accepted. As `Shortcut` items they
 * would take Space and the arrow keys away from the focused button, list or text field.
 */
QtObject {
    id: root
    property var shell: null

    /** The numbers of the media types. One keeps its number when another comes, so they do not follow the switcher. */
    readonly property var mediaNumbers: ({ music: 1, movies: 2, tv: 3, podcasts: 4, concerts: 5, ebooks: 6, audiobooks: 7 })
    readonly property var mediaTypes: (root.shell && root.shell.sidebar ? root.shell.sidebar.model.mediaTypes : [])
        .slice().sort((one, other) => root.mediaNumbers[one] - root.mediaNumbers[other])
    readonly property var viewLabels: ["Grid", "List", "Column browser", "Timeline", "Activity feed", "Discover"]

    readonly property var groups: [
        { title: "Transport", entries: [
            { keys: ["Space"], label: "Play or pause", key: Qt.Key_Space, run: () => root.shell.playback.togglePlayPause() },
            { keys: ["Ctrl+Right"], label: "Next track", key: Qt.Key_Right, modifiers: Qt.ControlModifier,
              run: () => root.shell.playback.playNext() },
            { keys: ["Ctrl+Left"], label: "Previous track", key: Qt.Key_Left, modifiers: Qt.ControlModifier,
              run: () => root.shell.playback.playPrevious() },
            { keys: ["Shift+Right"], label: "Seek forward 10 seconds", key: Qt.Key_Right, modifiers: Qt.ShiftModifier,
              repeats: true, run: () => root.shell.seekBy(10) },
            { keys: ["Shift+Left"], label: "Seek back 10 seconds", key: Qt.Key_Left, modifiers: Qt.ShiftModifier,
              repeats: true, run: () => root.shell.seekBy(-10) },
            { keys: ["S"], label: "Toggle shuffle", key: Qt.Key_S, run: () => root.shell.playback.toggleShuffle() },
            { keys: ["R"], label: "Change repeat mode", key: Qt.Key_R, run: () => root.shell.playback.toggleRepeat() },
            { keys: ["M"], label: "Toggle mute", key: Qt.Key_M, run: () => root.shell.playback.toggleMute() }
        ] },
        { title: "Volume", entries: [
            { keys: ["Ctrl+Up"], label: "Volume up", key: Qt.Key_Up, modifiers: Qt.ControlModifier,
              repeats: true, run: () => root.shell.changeVolume(0.05) },
            { keys: ["Ctrl+Down"], label: "Volume down", key: Qt.Key_Down, modifiers: Qt.ControlModifier,
              repeats: true, run: () => root.shell.changeVolume(-0.05) },
            { keys: ["Shift+Up"], label: "Volume up by a larger step", key: Qt.Key_Up, modifiers: Qt.ShiftModifier,
              repeats: true, run: () => root.shell.changeVolume(0.1) },
            { keys: ["Shift+Down"], label: "Volume down by a larger step", key: Qt.Key_Down, modifiers: Qt.ShiftModifier,
              repeats: true, run: () => root.shell.changeVolume(-0.1) }
        ] },
        { title: "Navigation", entries: [
            { keys: ["Alt+Left", "Backspace"], label: "Go back", key: Qt.Key_Backspace, run: () => root.shell.back() },
            { keys: ["Alt+Right"], label: "Go forward" },
            { keys: ["F6", "Shift+F6"], label: "Next or previous part of the window" },
            { keys: ["Arrow keys"], label: "Move inside a grid or list" },
            { keys: ["Up", "Down"], label: "Scroll the page" },
            { keys: ["Page Up", "Page Down"], label: "Scroll by a page" },
            { keys: ["Home", "End"], label: "Go to the start or the end" },
            { keys: ["G"], label: "Go to the playing track", key: Qt.Key_G, run: () => root.shell.selectPlayingAlbum() }
        ] },
        { title: "Lists of songs", entries: [
            { keys: ["Shift+Up", "Shift+Down"], label: "Select more songs" },
            { keys: ["Ctrl+Space"], label: "Add the song to the selection" },
            { keys: ["Ctrl+A"], label: "Select all songs" },
            { keys: ["Esc"], label: "Clear the selection" },
            { keys: ["Del"], label: "Remove from your playlist" }
        ] },
        ...(root.mediaTypes.includes("ebooks") ? [{ title: "An open issue or book", entries: [
            { keys: ["B"], label: "Set or remove a bookmark" },
            { keys: ["O"], label: "Open or close pages or contents, and bookmarks" },
            { keys: ["+", "-", "0"], label: "Larger or smaller pages or text, or back to 100\u00a0%" },
            { keys: ["Ctrl+F"], label: "Search the issue or book" },
            { keys: ["F3", "Shift+F3"], label: "Next or previous find" },
            { keys: ["Backspace"], label: "Go back to the page before a jump" },
            { keys: ["Enter"], label: "Go to the words of the page, then to their actions" },
            { keys: ["Shift+Arrow keys"], label: "Select words" },
            { keys: ["Ctrl+Enter"], label: "Save the note" },
            { keys: ["Ctrl+C"], label: "Copy the selected words" },
            { keys: ["F"], label: "Full screen" }
        ] }] : []),
        { title: "Search", entries: [
            { keys: ["Ctrl+K"], label: "Quick search" },
            { keys: ["/", "Ctrl+F"], label: "Focus the search field", text: "/", run: () => root.shell.focusSearch() }
        ] },
        { title: "Media type", entries: root.mediaTypes.map(media => ({
            keys: ["Ctrl+" + root.mediaNumbers[media]], label: media === "tv" ? "TV shows" : root.shell.sidebar.model.labelForMedia(media),
            key: Qt.Key_0 + root.mediaNumbers[media], modifiers: Qt.ControlModifier,
            run: () => root.shell.openMedia(media)
        })) },
        { title: "View mode", entries: root.viewLabels.map((label, index) => ({
            keys: [String(index + 1)], label: label, key: Qt.Key_1 + index, run: () => root.shell.showBrowseView(index)
        })) },
        { title: "Queue and panel", entries: [
            { keys: ["Q"], label: "Queue", key: Qt.Key_Q, run: () => root.shell.showContextTab("queue") },
            { keys: ["L"], label: "Lyrics", key: Qt.Key_L, run: () => root.shell.showContextTab("lyrics") },
            { keys: ["I"], label: "Details", key: Qt.Key_I, run: () => root.shell.showContextTab("details") },
            { keys: ["Ctrl+Backspace"], label: "Clear the queue", key: Qt.Key_Backspace, modifiers: Qt.ControlModifier,
              run: () => root.shell.clearQueue() },
            { keys: ["Ctrl+Z"], label: "Undo clearing the queue", key: Qt.Key_Z, modifiers: Qt.ControlModifier,
              run: () => root.shell.playback.undoClearQueue() },
            { keys: ["Ctrl+J"], label: "Open or close the panel" }
        ] },
        { title: "General", entries: [
            { keys: ["Esc"], label: "Close the dialog or panel", key: Qt.Key_Escape, run: () => root.shell.closeFocusedPanel() },
            { keys: ["F", "Ctrl+Shift+L"], label: "Fullscreen lyrics", key: Qt.Key_F, run: () => root.shell.showLyricsOfTrack() },
            { keys: ["F11"], label: "Full screen" },
            { keys: ["Ctrl+,"], label: "Settings" },
            { keys: ["Ctrl+B"], label: "Collapse or expand the sidebar" },
            { keys: ["Ctrl+Shift+M"], label: "Switch to TV mode" },
            { keys: ["Ctrl+W"], label: "Close the window" },
            { keys: ["Ctrl+Q"], label: "Quit" },
            { keys: ["?", "F1"], label: "Show these shortcuts", text: "?", run: () => root.shell.toggleShortcutsHelp() }
        ] }
    ]

    /** Runs the entry for `event`. False when none matches or its action does not apply now. */
    function handle(event) {
        const modifiers = event.modifiers & (Qt.ControlModifier | Qt.ShiftModifier | Qt.AltModifier | Qt.MetaModifier);
        for (const group of root.groups) {
            for (const entry of group.entries) {
                // A character sits on another key, with or without Shift, in each keyboard layout.
                const matches = entry.text !== undefined
                    ? entry.text === event.text && (modifiers & ~Qt.ShiftModifier) === 0
                    : entry.key === event.key && (entry.modifiers || Qt.NoModifier) === modifiers;
                if (!matches) continue;
                if (event.isAutoRepeat && entry.repeats !== true) return true;
                return entry.run() !== false;
            }
        }
        return false;
    }
}
