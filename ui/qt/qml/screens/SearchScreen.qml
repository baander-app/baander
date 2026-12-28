import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "searchScreen"
    property var searchModel: null
    property int searchDelay: 120
    property int activeGroupIndex: 0

    readonly property alias query: keyboard.text
    readonly property string state: searchModel && searchModel.state ? searchModel.state : "idle"
    readonly property string errorMessage: searchModel && searchModel.errorMessage ? searchModel.errorMessage : ""
    readonly property var groups: searchModel && searchModel.groups ? searchModel.groups : []
    readonly property var visibleGroups: {
        const out = [];
        for (let i = 0; i < groups.length; ++i) {
            if (groups[i] && groups[i].items && groups[i].items.length > 0) out.push(groups[i]);
        }
        return out;
    }
    readonly property bool hasResultGroups: state === "ready" && visibleGroups.length > 0
    readonly property int wideKeyboardWidth: 4 * 160 + 3 * Theme.space.sm
    /** Where two tiles have no room beside the keyboard, the results are below it and take the whole page while they have the focus. */
    readonly property bool narrow: root.width - root.wideKeyboardWidth - 2 * Theme.space.md < 2 * (Theme.tile.squareWidth + Theme.tile.gap)
    readonly property bool resultsAlone: root.narrow && root.hasResultGroups && resultsPane.activeFocus

    property alias keyboard: keyboard
    property alias resultsFlickable: resultsFlickable
    property alias resultsColumn: resultsColumn
    property alias groupRepeater: groupRepeater
    property alias loadingState: loadingState
    property alias messageState: messageState
    property alias hintText: hintLabel

    signal itemActivated(string kind, string publicId, var item)

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function scheduleSearch(text) {
        searchTimer.stop();
        const trimmed = String(text || "").trim();
        if (trimmed.length === 0) {
            if (root.searchModel && typeof root.searchModel.clear === "function") root.searchModel.clear();
            return;
        }
        if (!root.searchModel || typeof root.searchModel.search !== "function") return;
        if (root.searchDelay <= 0) root.searchModel.search(trimmed);
        else searchTimer.restart();
    }

    function retrySearch() {
        if (!root.searchModel) return;
        const trimmed = root.query.trim();
        if (trimmed.length === 0) return;
        if (typeof root.searchModel.retry === "function") root.searchModel.retry();
        else if (typeof root.searchModel.search === "function") root.searchModel.search(trimmed);
    }

    function singularKind(groupKind) {
        if (groupKind === "albums") return "album";
        if (groupKind === "artists") return "artist";
        if (groupKind === "songs") return "song";
        if (groupKind === "movies") return "movie";
        if (groupKind === "series") return "series";
        return groupKind || "album";
    }

    function focusResults(rowIndex, column) {
        if (groupRepeater.count === 0) return;
        const clamped = Math.max(0, Math.min(groupRepeater.count - 1, rowIndex));
        root.activeGroupIndex = clamped;
        const row = groupRepeater.itemAt(clamped);
        if (!row) return;
        row.focusItem(column >= 0 ? column : row.currentIndex);
        ensureGroupVisible(clamped);
    }

    function focusKeyboard() {
        keyboard.focusInitial();
    }

    function ensureGroupVisible(index) {
        const row = groupRepeater.itemAt(index);
        if (!row) return;
        const top = resultsColumn.y + row.y - Theme.space.md;
        const bottom = resultsColumn.y + row.y + row.height - resultsFlickable.height;
        resultsFlickable.contentY = Math.max(0, bottom, Math.min(top, resultsFlickable.contentY));
    }

    function focusInitial() {
        keyboard.focusInitial();
    }

    function saveState() {
        return {
            activeGroupIndex: root.activeGroupIndex,
            contentY: resultsFlickable.contentY
        };
    }

    function restoreState(state) {
        if (!state) return;
        root.activeGroupIndex = state.activeGroupIndex || 0;
        const maxY = Math.max(0, resultsFlickable.contentHeight - resultsFlickable.height);
        resultsFlickable.contentY = Math.max(0, Math.min(maxY, state.contentY || 0));
    }

    Timer {
        id: searchTimer
        interval: root.searchDelay
        repeat: false
        onTriggered: {
            if (root.searchModel && typeof root.searchModel.search === "function") {
                const trimmed = root.query.trim();
                if (trimmed.length > 0) root.searchModel.search(trimmed);
            }
        }
    }

    Connections {
        target: keyboard
        function onTextChanged() {
            root.scheduleSearch(keyboard.text);
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    OnScreenKeyboard {
        id: keyboard
        objectName: "searchKeyboard"
        x: Theme.space.md
        y: Theme.space.md
        opacity: root.resultsAlone ? 0 : 1
        columns: root.narrow ? 10 : 4
        keyGap: root.narrow ? Theme.space.xs : Theme.space.sm
        keyWidth: root.narrow ? Math.floor((root.width - 2 * Theme.space.md + keyboard.keyGap) / keyboard.columns) - keyboard.keyGap : 160
        keyHeight: Theme.space.xl
        previewLines: root.narrow ? 1 : 2
        allowFocusExit: true

        onFocusExitRequested: function(direction) {
            if (direction === "down" && root.hasResultGroups) root.focusResults(0, 0);
        }
    }

    FocusScope {
        id: resultsPane
        objectName: "searchResultsPane"
        x: root.narrow ? 0 : keyboard.x + keyboard.width
        y: root.resultsAlone ? 0 : root.narrow ? keyboard.y + keyboard.height + Theme.space.md : Theme.space.md
        width: root.width - x
        height: root.height - y

        TypeText {
            id: resultsHeading
            x: Theme.space.md
            width: parent.width - 2 * Theme.space.md
            visible: !root.narrow
            text: "Results"
            typeRole: Theme.text.title
            color: Theme.color.foreground
        }

        Item {
            id: resultsArea
            x: 0
            y: root.narrow ? 0 : resultsHeading.height + Theme.space.sm
            width: parent.width
            height: Math.max(0, parent.height - y)

            TypeText {
                id: hintLabel
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.leftMargin: Theme.space.md
                anchors.rightMargin: Theme.space.md
                anchors.verticalCenter: parent.verticalCenter
                visible: root.state === "idle"
                text: root.query.length > 0
                    ? "Press OK on a character, then Down to reach the results."
                    : "Use the on-screen keyboard to search your library."
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                wrapMode: Text.WordWrap
            }

            ListState {
                id: loadingState
                objectName: "searchLoadingState"
                anchors.fill: parent
                visible: root.state === "loading"
                state: "loading"
            }

            ListState {
                id: messageState
                objectName: "searchMessageState"
                anchors.fill: parent
                visible: root.state === "noResults" || root.state === "serverUnreachable"
                    || root.state === "rowError"
                state: root.state
                query: root.query.trim()
                message: (root.state === "serverUnreachable" || root.state === "rowError")
                    && root.errorMessage.length > 0 ? root.errorMessage : ""
                onRetryRequested: root.retrySearch()
            }

            Flickable {
                id: resultsFlickable
                objectName: "searchResultsFlickable"
                anchors.fill: parent
                visible: root.hasResultGroups
                clip: true
                interactive: false
                contentWidth: width
                contentHeight: resultsColumn.height + 2 * Theme.space.md

                Column {
                    id: resultsColumn
                    x: 0
                    y: Theme.space.md
                    width: resultsFlickable.width
                    spacing: Theme.row.gap

                    Repeater {
                        id: groupRepeater
                        model: root.visibleGroups

                        delegate: MediaRow {
                            id: groupRow
                            objectName: "searchGroup-" + (modelData.id || index)
                            width: resultsColumn.width
                            title: modelData.title || ""
                            model: modelData.items || []
                            tileKind: modelData.shape || "square"

                            readonly property int groupIndex: index
                            readonly property string groupKind: modelData.kind || modelData.id || ""

                            onActivated: function(index, item) {
                                root.activeGroupIndex = groupRow.groupIndex;
                                const kind = item && item.kind ? item.kind : root.singularKind(groupRow.groupKind);
                                const publicId = item && item.publicId ? item.publicId : "";
                                root.itemActivated(kind, publicId, item);
                            }
                            onActiveFocusChanged: {
                                if (activeFocus) root.activeGroupIndex = groupRow.groupIndex;
                            }
                        }
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const key = event.key;
        if (key === Qt.Key_Escape || key === Qt.Key_Back) return;
        if (!root.hasResultGroups) return;
        const active = root.Window.activeFocusItem;
        if (!isDescendant(active, resultsFlickable)) return;
        const row = groupRepeater.itemAt(root.activeGroupIndex);
        if (key === Qt.Key_Up) {
            if (root.activeGroupIndex > 0) {
                focusResults(root.activeGroupIndex - 1, row ? row.currentIndex : 0);
            } else {
                focusKeyboard();
            }
            event.accepted = true;
        } else if (key === Qt.Key_Down) {
            if (root.activeGroupIndex + 1 < groupRepeater.count) {
                focusResults(root.activeGroupIndex + 1, row ? row.currentIndex : 0);
            }
            event.accepted = true;
        }
    }
}
