import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string activeEntry: "music"
    property bool showNowPlaying: false
    property int currentIndex: 0

    readonly property var entries: [
        { id: "music", label: "Music" },
        { id: "movies", label: "Movies" },
        { id: "tv", label: "TV" },
        { id: "search", label: "Search" },
        { id: "nowPlaying", label: "Now playing" },
        { id: "who", label: "Who's listening" },
        { id: "boxSettings", label: "Box settings" }
    ]
    readonly property int visibleCount: visibleEntries().length

    property alias entryRepeater: entryRepeater

    signal entryActivated(string id)
    signal entryFocused(string id)

    implicitWidth: Theme.tile.posterWidth
    width: implicitWidth

    onShowNowPlayingChanged: {
        if (!root.showNowPlaying) {
            const focused = root.Window.activeFocusItem;
            if (focused && focused.objectName === "rail-entry-nowPlaying") root.focusInitial();
        }
    }

    function entryVisible(id) {
        return id !== "nowPlaying" || root.showNowPlaying;
    }

    function entryIndex(id) {
        for (let i = 0; i < root.entries.length; i++) {
            if (root.entries[i].id === id) return i;
        }
        return -1;
    }

    function visibleEntries() {
        const list = [];
        for (let i = 0; i < root.entries.length; i++) {
            if (root.entryVisible(root.entries[i].id)) list.push(root.entries[i]);
        }
        return list;
    }

    function itemForEntry(id) {
        const entry = root.entryIndex(id);
        if (entry < 0) return null;
        return entryRepeater.itemAt(entry);
    }

    function focusIndex(index) {
        const list = root.visibleEntries();
        if (list.length === 0) {
            root.forceActiveFocus();
            return false;
        }
        const clamped = Math.max(0, Math.min(list.length - 1, index));
        root.currentIndex = clamped;
        const id = list[clamped].id;
        const item = root.itemForEntry(id);
        if (!item) return false;
        item.forceActiveFocus();
        root.entryFocused(id);
        return true;
    }

    function focusEntry(id) {
        const list = root.visibleEntries();
        for (let i = 0; i < list.length; i++) {
            if (list[i].id === id) return root.focusIndex(i);
        }
        return false;
    }

    function focusInitial() {
        if (!root.focusEntry(root.activeEntry)) root.focusIndex(0);
    }

    Column {
        id: column
        anchors.fill: parent
        spacing: Theme.space.sm

        Repeater {
            id: entryRepeater
            model: root.entries

            delegate: Focusable {
                id: entryItem
                visible: root.entryVisible(modelData.id)
                objectName: "rail-entry-" + modelData.id
                width: parent.width
                height: Theme.row.listHeight
                radius: Theme.radius.md

                onActivated: root.entryActivated(modelData.id)
                onActiveFocusChanged: {
                    if (activeFocus) {
                        const list = root.visibleEntries();
                        for (let i = 0; i < list.length; i++) {
                            if (list[i].id === modelData.id) root.currentIndex = i;
                        }
                    }
                }

                Rectangle {
                    anchors.fill: parent
                    radius: Theme.radius.md
                    color: root.activeEntry === modelData.id ? Theme.color.muted : "transparent"
                }

                Rectangle {
                    anchors.left: parent.left
                    anchors.top: parent.top
                    anchors.bottom: parent.bottom
                    width: Theme.focus.ringWidth
                    radius: Theme.focus.ringWidth / 2
                    color: Theme.color.accentText
                    visible: root.activeEntry === modelData.id
                }

                TypeText {
                    anchors.fill: parent
                    anchors.leftMargin: Theme.space.sm
                    anchors.rightMargin: Theme.space.sm
                    text: modelData.label
                    typeRole: Theme.text.body
                    color: root.activeEntry === modelData.id
                        ? Theme.color.foreground : Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignLeft
                    verticalAlignment: Text.AlignVCenter
                    elide: Text.ElideRight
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
