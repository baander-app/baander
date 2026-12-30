import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The search: the typed words and their keys at the left, and what they find beside them. Before anybody types, what was
 * played last stands there. A real keyboard types wherever the focus is on the page.
 */
FocusScope {
    id: root
    objectName: "searchScreen"
    property var searchModel: null
    /** What was played last, as MediaTile shows it. */
    property var recent: []
    property int searchDelay: 120
    property int activeGroupIndex: 0

    readonly property alias query: keyboard.text
    readonly property string words: root.query.trim()
    readonly property string state: searchModel && searchModel.state ? searchModel.state : "idle"
    readonly property string errorMessage: searchModel && searchModel.errorMessage ? searchModel.errorMessage : ""
    readonly property var visibleGroups: root.words.length === 0 ? [{ id: "recent", title: "Recently played", items: root.recent }].filter(group => group.items.length > 0)
        : (root.state === "ready" ? root.searchModel.groups || [] : []).filter(group => group?.items?.length > 0)
    readonly property bool failed: root.words.length > 0 && (root.state === "serverUnreachable" || root.state === "rowError")

    readonly property bool isInResults: beside.activeFocus && !failureState.activeFocus

    readonly property alias keyboard: keyboard
    readonly property alias typedText: typedText
    readonly property alias resultsFlickable: results
    readonly property alias groupRepeater: groupRepeater
    readonly property alias loadingState: loadingState
    readonly property alias failureState: failureState
    readonly property alias nothingText: nothingLabel

    signal itemActivated(string kind, string publicId, var item)

    function groupAt(index: int): MediaRow {
        return groupRepeater.itemAt(index) as MediaRow;
    }

    function search() {
        if (root.words.length > 0) root.searchModel?.search(root.words);
    }

    function retrySearch() {
        if (typeof root.searchModel?.retry === "function") root.searchModel.retry();
        else root.search();
    }

    function singularKind(groupKind) {
        const singular = { albums: "album", artists: "artist", songs: "song", movies: "movie" };
        return singular[groupKind] ?? (groupKind || "album");
    }

    function focusInitial() {
        keyboard.focusInitial();
    }

    function focusResults(index, column) {
        const clamped = Math.max(0, Math.min(groupRepeater.count - 1, index));
        const group = root.groupAt(clamped);
        if (!group) return;
        root.activeGroupIndex = clamped;
        group.focusItem(column ?? group.currentIndex);
        const from = results.contentY;
        const bottom = group.y + group.height - results.height + 2 * results.margin;
        results.contentY = Math.max(0, bottom, Math.min(group.y, results.contentY));
        glide.movedY(results.contentY - from);
    }

    /** The row of the results that lies nearest to a key. */
    function groupBeside(key: Item): int {
        const middle = key.mapToItem(groups, 0, key.height / 2).y;
        let nearest = 0;
        for (let i = 1; i < groupRepeater.count; ++i) {
            const away = index => Math.abs(root.groupAt(index).y + root.groupAt(index).height / 2 - middle);
            if (away(i) < away(nearest)) nearest = i;
        }
        return nearest;
    }

    function moveRight(): bool {
        if (failureState.visible) failureState.focusInitial();
        else if (groupRepeater.count > 0) root.focusResults(root.groupBeside(keyboard.keyRepeater.itemAt(keyboard.activeKeyIndex)));
        else return false;
        return true;
    }

    /** The results that had the focus go with the words that found them. */
    function keepFocus() {
        const isShown = failureState.activeFocus ? failureState.visible : results.visible;
        if (beside.activeFocus && !isShown) keyboard.focusInitial();
    }

    function saveState() {
        return { activeGroupIndex: root.activeGroupIndex, contentY: results.contentY };
    }

    function restoreState(state) {
        if (!state) return;
        root.activeGroupIndex = state.activeGroupIndex || 0;
        results.contentY = Math.max(0, Math.min(Math.max(0, results.contentHeight - results.height), state.contentY || 0));
        glide.settle();
    }

    onWordsChanged: {
        results.contentY = 0;
        searchTimer.stop();
        if (root.words.length === 0) root.searchModel?.clear();
        else if (root.searchDelay <= 0) root.search();
        else searchTimer.restart();
    }
    onStateChanged: Qt.callLater(root.keepFocus)
    onVisibleGroupsChanged: Qt.callLater(root.keepFocus)

    Timer {
        id: searchTimer
        interval: root.searchDelay
        onTriggered: root.search()
    }

    // A tile would take the key for OK, but here it belongs to the words.
    Shortcut {
        sequence: "Space"
        enabled: root.visible && root.enabled && root.isInResults
        onActivated: {
            keyboard.add(" ");
            keyboard.typed();
        }
    }

    Column {
        id: typing
        x: Theme.space.md
        width: 620
        spacing: 24

        TypeText {
            height: Theme.row.listHeight - parent.spacing
            text: "Search"
            typeRole: Theme.text.titleLg
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypedText {
            id: typedText
            objectName: "searchWords"
            width: parent.width
            text: keyboard.text
            placeholder: "Search your library"
            icon: "search"
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "searchKeyboard"
            width: parent.width
            // As many as have room above the keys.
            maxLength: 120
            onTyped: if (!keyboard.activeFocus) keyboard.focusInitial()
        }
    }

    FocusScope {
        id: beside
        x: typing.x + typing.width
        width: root.width - x
        height: root.height

        ListState {
            id: loadingState
            objectName: "searchLoadingState"
            anchors.fill: parent
            visible: root.words.length > 0 && root.state === "loading"
            state: "loading"
        }

        ListState {
            id: failureState
            objectName: "searchFailureState"
            anchors.fill: parent
            visible: root.failed
            state: root.failed ? root.state : "noResults"
            message: root.state === "rowError" ? root.errorMessage : ""
            onRetryRequested: root.retrySearch()
        }

        TypeText {
            id: nothingLabel
            objectName: "searchNothing"
            x: Theme.space.md
            y: Theme.space.sm
            width: parent.width - 2 * x
            visible: root.words.length > 0 && root.state === "noResults"
            text: "Nothing in your library matches “" + root.words + "”."
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
        }

        Flickable {
            id: results
            objectName: "searchResults"
            readonly property int margin: Theme.safeArea.vertical
            // The rows run on to the edges of the screen.
            y: -results.margin
            width: parent.width + Theme.safeArea.horizontal
            height: parent.height + 2 * results.margin
            visible: groupRepeater.count > 0
            clip: true
            // The page moves the focus and scrolls by itself.
            interactive: false
            contentWidth: width
            contentHeight: groups.height + 2 * results.margin

            Glide { id: glide; limit: results.height }

            Column {
                id: groups
                y: results.margin
                width: beside.width
                transform: glide

                Repeater {
                    id: groupRepeater
                    // By number, so that a row that is read again keeps its place and the focus.
                    model: root.visibleGroups.length

                    delegate: MediaRow {
                        id: groupRow
                        required property int index
                        readonly property var group: root.visibleGroups[groupRow.index] ?? ({})

                        objectName: "searchGroup-" + (groupRow.group.id || groupRow.index)
                        width: groups.width
                        title: groupRow.group.title || ""
                        model: groupRow.group.items || []
                        tileKind: groupRow.group.shape || "square"

                        onActivated: function(index, item) {
                            root.itemActivated(item.kind || root.singularKind(groupRow.group.kind || groupRow.group.id), item.publicId || "", item);
                        }
                        onActiveFocusChanged: if (activeFocus) root.activeGroupIndex = groupRow.index
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (keyboard.type(event)) {
            event.accepted = true;
        } else if (root.isInResults && (event.key === Qt.Key_Up || event.key === Qt.Key_Down)) {
            const next = root.activeGroupIndex + (event.key === Qt.Key_Down ? 1 : -1);
            if (next >= 0 && next < groupRepeater.count) root.focusResults(next);
            event.accepted = true;
        } else if (event.key === Qt.Key_Right && keyboard.activeFocus) {
            event.accepted = root.moveRight();
        } else if (event.key === Qt.Key_Left && !keyboard.activeFocus) {
            keyboard.focusInitial();
            event.accepted = true;
        }
    }
}
