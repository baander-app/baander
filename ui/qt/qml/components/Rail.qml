import QtQuick
import Baander.Theme

/** The places of the TV mode. Focus that comes from the page lands on the open entry. */
FocusScope {
    id: root
    property string activeEntry: "music"
    property bool showNowPlaying: false
    /** The kinds of media there is something of, by their entries' names. Null until the server has said so. */
    property var kinds: null
    property int currentIndex: 0

    readonly property var entries: [
        { id: "music", label: "Music", kind: true },
        { id: "movies", label: "Movies", kind: true },
        { id: "tv", label: "TV", kind: true },
        { id: "radio", label: "Radio", kind: true, waits: true },
        { id: "podcasts", label: "Podcasts", kind: true, waits: true },
        { id: "audiobooks", label: "Audiobooks", kind: true, waits: true },
        { id: "search", label: "Search" },
        { id: "nowPlaying", label: "Now playing" },
        { id: "who", label: "Who's listening" },
        { id: "settings", label: "Settings" }
    ]
    /** Without any library the pages of music, films and series stay, because they say why they are empty. */
    readonly property bool hasLibraries: root.kinds !== null && root.kinds !== undefined && root.kinds.some(kind => kind !== "radio")
    readonly property var visibleEntries: root.entries.filter(entry => entry.id === "nowPlaying" ? root.showNowPlaying
        : !entry.kind || (root.kinds ?? []).includes(entry.id) || !root.hasLibraries && !entry.waits)
    readonly property int visibleCount: root.visibleEntries.length

    readonly property alias entryRepeater: entryRepeater

    signal entryActivated(string id)
    signal entryFocused(string id)

    implicitWidth: 300
    width: implicitWidth

    // An entry that goes while it has the focus would keep it without being seen.
    onVisibleEntriesChanged: {
        const focused = root.entries.find(entry => root.itemForEntry(entry.id)?.activeFocus);
        if (!focused) return;
        const index = root.visibleEntries.findIndex(entry => entry.id === focused.id);
        if (index < 0) root.focusInitial();
        else root.currentIndex = index;
    }

    function itemForEntry(id) {
        const index = root.entries.findIndex(entry => entry.id === id);
        return index < 0 ? null : entryRepeater.itemAt(index);
    }

    function focusIndex(index) {
        if (root.visibleCount === 0) {
            root.forceActiveFocus();
            return false;
        }
        root.currentIndex = Math.max(0, Math.min(root.visibleCount - 1, index));
        const id = root.visibleEntries[root.currentIndex].id;
        const item = root.itemForEntry(id);
        if (!item) return false;
        item.forceActiveFocus();
        root.entryFocused(id);
        return true;
    }

    function focusEntry(id) {
        const index = root.visibleEntries.findIndex(entry => entry.id === id);
        return index >= 0 && root.focusIndex(index);
    }

    function focusInitial() {
        if (!root.focusEntry(root.activeEntry)) root.focusIndex(0);
    }

    Column {
        anchors.fill: parent
        spacing: Theme.space.xs

        Repeater {
            id: entryRepeater
            model: root.entries

            delegate: Focusable {
                id: entryItem
                required property var modelData
                readonly property bool open: root.activeEntry === entryItem.modelData.id

                objectName: "rail-entry-" + entryItem.modelData.id
                visible: root.visibleEntries.some(entry => entry.id === entryItem.modelData.id)
                width: root.width
                height: 84
                radius: Theme.radius.md
                grows: false

                Accessible.role: Accessible.PageTab
                Accessible.name: entryItem.modelData.label
                Accessible.selected: entryItem.open
                Accessible.onPressAction: entryItem.activated()

                onActivated: root.entryActivated(entryItem.modelData.id)
                onActiveFocusChanged: {
                    if (activeFocus) root.currentIndex = root.visibleEntries.findIndex(entry => entry.id === entryItem.modelData.id);
                }

                Rectangle {
                    anchors.fill: parent
                    radius: Theme.radius.md
                    color: Theme.color.accentText
                    visible: entryItem.open
                }

                // Cut to the corners of the entry, so that the mark follows them.
                Rectangle {
                    anchors.fill: parent
                    anchors.leftMargin: 4
                    topLeftRadius: Math.max(0, Theme.radius.md - 4)
                    bottomLeftRadius: Math.max(0, Theme.radius.md - 4)
                    topRightRadius: Theme.radius.md
                    bottomRightRadius: Theme.radius.md
                    color: Theme.color.muted
                    visible: entryItem.open
                }

                TypeText {
                    anchors.fill: parent
                    anchors.leftMargin: Theme.space.md
                    anchors.rightMargin: Theme.space.sm
                    text: entryItem.modelData.label
                    typeRole: Theme.text.body
                    color: entryItem.open || entryItem.activeFocus ? Theme.color.foreground : Theme.color.mutedForeground
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Up) {
            if (root.currentIndex > 0) root.focusIndex(root.currentIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            if (root.currentIndex < root.visibleCount - 1) root.focusIndex(root.currentIndex + 1);
            event.accepted = true;
        }
    }
}
