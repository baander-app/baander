import QtQuick
import Baander.Theme

FocusScope {
    id: shell
    property string activeRailEntry: "music"
    property bool musicPlaying: false
    property var members: []

    property alias contentArea: safeArea
    property alias rail: rail
    property alias navigationStack: stack
    property alias memberPanel: memberPanel
    property alias prompt: prompt

    signal railEntryActivated(string id)
    signal memberChosen(int index, var member)
    signal memberPanelClosed()
    signal contentFocusRequested()

    function focusInitial() {
        rail.focusInitial();
    }

    Component.onCompleted: {
        focusInitial();
    }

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
        activeEntry: shell.activeRailEntry
        showNowPlaying: shell.musicPlaying

        onEntryActivated: function(id) {
            if (id === "who") {
                if (memberPanel.open) memberPanel.close();
                else memberPanel.open = true;
            } else {
                shell.activeRailEntry = id;
                shell.railEntryActivated(id);
            }
        }
    }

    Item {
        id: mainContentArea
        objectName: "shellContentArea"
        x: safeArea.x + rail.width + Theme.space.md
        y: safeArea.y
        width: Math.max(0, safeArea.width - rail.width - Theme.space.md)
        height: safeArea.height

        NavigationStack {
            id: stack
            anchors.fill: parent
        }
    }

    Panel {
        id: memberPanel
        objectName: "shellMemberPanel"
        x: safeArea.x + rail.width + Theme.space.sm
        y: safeArea.y
        z: 100
        title: "Who's listening"
        model: shell.members
        open: false

        onChosen: function(index, member) {
            shell.memberChosen(index, member);
        }

        onClosed: {
            shell.memberPanelClosed();
        }
    }

    Prompt {
        id: prompt
        objectName: "shellPrompt"
        x: 0
        y: 0
        width: shell.width
        height: shell.height
        z: 200
        open: false
    }

    onMusicPlayingChanged: {
        if (!musicPlaying && activeRailEntry === "nowPlaying") activeRailEntry = "music";
    }

    Keys.onPressed: function(event) {
        const back = event.key === Qt.Key_Escape || event.key === Qt.Key_Back;
        if (back && memberPanel.open) {
            memberPanel.close();
            event.accepted = true;
            return;
        }
        if (memberPanel.open && rail.activeFocus && event.key === Qt.Key_Right) {
            memberPanel.focusFirst();
            event.accepted = true;
            return;
        }
        if (memberPanel.open && memberPanel.activeFocus && event.key === Qt.Key_Left) {
            if (rail.focusEntry("who")) event.accepted = true;
            return;
        }
        if (rail.activeFocus && !memberPanel.open && event.key === Qt.Key_Right) {
            shell.contentFocusRequested();
            event.accepted = true;
        }
    }
}
