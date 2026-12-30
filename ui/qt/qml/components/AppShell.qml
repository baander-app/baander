import QtQuick
import Baander.Theme

/** The rail of the TV mode with the open page beside it, inside the safe area of the canvas. */
FocusScope {
    id: shell
    /** The start page that is open. */
    property string activeRailEntry: "music"
    property bool nowPlayingOpen: false
    property bool musicPlaying: false
    /** The kinds of media there is something of, see Rail. */
    property var kinds: null

    readonly property string markedEntry: shell.nowPlayingOpen ? "nowPlaying" : shell.activeRailEntry
    readonly property alias contentArea: safeArea
    readonly property alias rail: rail
    readonly property alias navigationStack: stack

    signal railEntryActivated(string id)
    signal contentFocusRequested()

    /** Pages that open over the shell leave its start page as it is. */
    readonly property var visitedEntries: ["nowPlaying", "who"]

    function focusInitial() {
        rail.focusInitial();
    }

    /** Opens the first kind of media that the member has when there is nothing of the open one. */
    function leaveMissingEntry() {
        if (!shell.kinds || rail.visibleEntries.some(entry => entry.id === shell.activeRailEntry)) return;
        const fromRail = rail.activeFocus;
        rail.entryActivated(rail.visibleEntries[0].id);
        if (fromRail) rail.focusInitial();
    }

    Component.onCompleted: shell.focusInitial()

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Item {
        id: safeArea
        objectName: "shellSafeArea"
        x: Theme.safeArea.horizontal
        y: Theme.safeArea.vertical
        width: Math.max(0, shell.width - 2 * Theme.safeArea.horizontal)
        height: Math.max(0, shell.height - 2 * Theme.safeArea.vertical)
    }

    Rail {
        id: rail
        objectName: "shellRail"
        x: safeArea.x
        y: safeArea.y
        width: implicitWidth
        height: safeArea.height
        activeEntry: shell.markedEntry
        showNowPlaying: shell.musicPlaying
        kinds: shell.kinds

        onVisibleEntriesChanged: shell.leaveMissingEntry()
        onEntryActivated: function(id) {
            if (!shell.visitedEntries.includes(id)) shell.activeRailEntry = id;
            shell.railEntryActivated(id);
        }
    }

    Item {
        id: mainContentArea
        objectName: "shellContentArea"
        x: safeArea.x + rail.width + Theme.space.sm
        y: safeArea.y
        width: Math.max(0, safeArea.width - rail.width - Theme.space.sm)
        height: safeArea.height

        NavigationStack {
            id: stack
            anchors.fill: parent
        }
    }

    Keys.onPressed: function(event) {
        if (rail.activeFocus && event.key === Qt.Key_Right) {
            shell.contentFocusRequested();
            event.accepted = true;
        } else if (stack.activeFocus && event.key === Qt.Key_Left && !event.isAutoRepeat) {
            rail.focusInitial();
            event.accepted = true;
        }
    }
}
