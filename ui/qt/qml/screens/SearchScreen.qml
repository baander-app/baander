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
    readonly property var resultsFlat: searchModel && searchModel.results ? searchModel.results : []
    readonly property var visibleGroups: {
        const out = [];
        for (let i = 0; i < groups.length; ++i) {
            if (groups[i] && groups[i].items && groups[i].items.length > 0) out.push(groups[i]);
        }
        return out;
    }
    readonly property bool hasResultGroups: state === "ready" && visibleGroups.length > 0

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
        const top = row.y;
        const bottom = top + row.height;
        let y = resultsFlickable.contentY;
        const margin = Theme.space.md;
        if (top - margin < y) y = Math.max(0, top - margin);
        else if (bottom + margin > y + resultsFlickable.height) y = bottom + margin - resultsFlickable.height;
        const maxY = Math.max(0, resultsFlickable.contentHeight - resultsFlickable.height);
        resultsFlickable.contentY = Math.max(0, Math.min(maxY, y));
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

    Row {
        anchors.fill: parent
        anchors.margins: Theme.space.md
        spacing: Theme.space.md

        OnScreenKeyboard {
            id: keyboard
            objectName: "searchKeyboard"
            width: implicitWidth
            height: implicitHeight
            columns: 4
            keyWidth: 160
            keyHeight: 64
            keyGap: Theme.space.sm
            allowFocusExit: true
            results: root.resultsFlat

            onFocusExitRequested: function(direction) {
                if (direction === "down" && root.hasResultGroups) root.focusResults(0, 0);
            }
        }

        Item {
            id: resultsPane
            objectName: "searchResultsPane"
            width: Math.max(0, parent.width - keyboard.width - Theme.space.md)
            height: parent.height

            TypeText {
                id: resultsHeading
                x: 0
                y: 0
                width: parent.width
                text: "Results"
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
            }

            Item {
                id: resultsArea
                x: 0
                y: resultsHeading.height + Theme.space.sm
                width: parent.width
                height: Math.max(0, parent.height - y)

                TypeText {
                    id: hintLabel
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    visible: root.state === "idle"
                    text: root.query.length > 0
                        ? "Press OK on a character, then Down to reach the results."
                        : "Use the on-screen keyboard to search your library."
                    typeRole: Theme.text.body
                    color: Theme.color.mutedForeground
                    horizontalAlignment: Text.AlignLeft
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
