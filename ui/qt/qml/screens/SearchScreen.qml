import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/**
 * The search: the typed words and their keys at the left, and beside them a row for each kind of item that they find. Before
 * anybody types, what was played last stands there. A real keyboard types wherever the focus is on the page.
 */
FocusScope {
    id: root
    objectName: "searchScreen"
    /** The names of the client core for the member who searches. */
    property var client: null
    /** What was played last, as MediaTile shows it. */
    property var recent: []
    /** The station that the player has. */
    property string playingId: ""
    property int searchDelay: 120

    readonly property alias query: keyboard.text
    readonly property string words: root.query.trim()
    /** What is looked for: the words of the last pause in the typing. */
    property string searched: ""
    /** The last words that nothing was found for. They stay until there is an answer for others. */
    property string unmatched: ""

    /** The FoundRows, one of each kind that the member has a library of. */
    property var kinds: []
    readonly property bool pending: root.words !== root.searched || kindsRead.loading || root.kinds.length !== kindRepeater.count
        || root.kinds.some(row => row.loading)
    readonly property bool failed: root.kinds.length > 0 && root.kinds.every(row => row.problem.length > 0)
    readonly property bool hasFound: root.kinds.some(row => row.shows)

    readonly property bool isInResults: beside.activeFocus && !failureState.activeFocus
    /** The row that had the focus last, or null when it was one of the keys. */
    property Item lastRow: null

    readonly property alias keyboard: keyboard
    readonly property alias typedText: typedText
    readonly property alias resultsFlickable: results
    readonly property alias recentRow: recentRow
    readonly property alias loadingState: loadingState
    readonly property alias failureState: failureState
    readonly property alias nothingText: nothingLabel

    /** The item is a tile of the client core, or of a station, a book or a podcast all that it says of it. */
    signal itemActivated(string kind, string publicId, var item)

    function takeKinds() {
        root.kinds = Array.from({ length: kindRepeater.count }, (_, index) => kindRepeater.itemAt(index));
    }

    function rowOf(kind: string): FoundRow {
        return root.kinds.find(row => row.kind.id === kind) ?? null;
    }

    /** The rows that there is something of, from above. */
    function shownRows(): var {
        groups.forceLayout();
        return (recentRow.count > 0 ? [recentRow] : []).concat(root.kinds.filter(row => row.shows));
    }

    /** Where the focus was last, and at first the keys. */
    function focusInitial() {
        if (root.shownRows().includes(root.lastRow)) root.focusRow(root.lastRow);
        else keyboard.focusInitial();
    }

    function focusRow(row: Item) {
        row.focusInitial();
        const from = results.contentY;
        const bottom = row.y + row.height - results.height + 2 * results.margin;
        results.contentY = Math.max(0, bottom, Math.min(row.y, results.contentY));
        glide.movedY(results.contentY - from);
    }

    /** The row whose middle lies nearest to this height of the results, or null. */
    function rowNear(y: real): Item {
        const away = row => Math.abs(row.y + row.height / 2 - y);
        return root.shownRows().reduce((nearest, row) => nearest === null || away(row) < away(nearest) ? row : nearest, null);
    }

    function moveRight(): bool {
        const key = keyboard.keyRepeater.itemAt(keyboard.activeKeyIndex);
        const row = root.rowNear(key.mapToItem(groups, 0, key.height / 2).y);
        if (row !== null) root.focusRow(row);
        else if (failureState.visible) failureState.focusInitial();
        else return false;
        return true;
    }

    function moveBetweenRows(step: int) {
        const rows = root.shownRows();
        const next = rows[rows.findIndex(row => row.activeFocus) + step];
        if (next) root.focusRow(next);
    }

    /** What had the focus may be gone with the news, and then what lies nearest gets it. */
    function keepFocus() {
        if (!root.visible || !beside.activeFocus) return;
        // An item that is hidden keeps the focus.
        if (failureState.visible && failureState.activeFocus || root.shownRows().some(row => row.activeFocus && row.isInPlace !== false)) return;
        const row = root.shownRows().includes(root.lastRow) ? root.lastRow : root.rowNear(root.lastRow?.y ?? 0);
        if (row !== null) root.focusRow(row);
        else if (failureState.visible) failureState.focusInitial();
        else keyboard.focusInitial();
    }

    function settle() {
        if (root.words.length === 0 || root.hasFound || root.failed) root.unmatched = "";
        else if (!root.pending) root.unmatched = root.searched;
        Qt.callLater(root.keepFocus);
    }

    function saveState() {
        return { contentY: results.contentY };
    }

    function restoreState(state) {
        if (!state) return;
        results.contentY = Math.max(0, Math.min(results.contentHeight - results.height, state.contentY));
        glide.settle();
    }

    onWordsChanged: {
        results.contentY = 0;
        searchTimer.stop();
        if (root.words.length === 0 || root.searchDelay <= 0) root.searched = root.words;
        else searchTimer.restart();
        root.settle();
    }
    onPendingChanged: root.settle()
    onFailedChanged: root.settle()
    onHasFoundChanged: root.settle()

    Timer {
        id: searchTimer
        interval: root.searchDelay
        onTriggered: root.searched = root.words
    }

    ClientRead {
        id: kindsRead
        client: root.client
        name: "search.kinds"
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
        // On a screen of 4:3 the keys leave room for a station beside them.
        width: Math.min(620, Math.round(root.width * 0.48))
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
            placeholder: "Search your library and the radio"
            icon: "search"
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "searchKeyboard"
            width: parent.width
            // As many as have room above the keys.
            maxLength: typing.width < 620 ? 75 : 120
            onTyped: if (!keyboard.activeFocus) keyboard.focusInitial()
            onActiveFocusChanged: if (keyboard.activeFocus) root.lastRow = null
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
            visible: root.words.length > 0 && root.pending && !root.hasFound && !root.failed && root.unmatched.length === 0
            state: "loading"
        }

        ListState {
            id: failureState
            objectName: "searchFailureState"
            anchors.fill: parent
            visible: root.words.length > 0 && root.failed
            state: "rowError"
            message: root.failed ? root.kinds[0].statusText : ""
            onRetryRequested: root.kinds.forEach(row => row.retry())
        }

        TypeText {
            id: nothingLabel
            objectName: "searchNothing"
            x: Theme.space.md
            y: Theme.space.sm
            width: parent.width - 2 * x
            visible: root.unmatched.length > 0
            text: "Nothing matches “" + root.unmatched + "”."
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

                MediaRow {
                    id: recentRow
                    objectName: "searchRecent"
                    width: groups.width
                    title: "Recently played"
                    model: root.words.length === 0 ? root.recent : []
                    tileKind: "square"
                    onModelChanged: Qt.callLater(root.keepFocus)
                    onActiveFocusChanged: if (recentRow.activeFocus) root.lastRow = recentRow
                    onActivated: (index, item) => root.itemActivated(item.kind, item.publicId || "", item)
                }

                Repeater {
                    id: kindRepeater
                    model: DesktopRowModel {
                        items: kindsRead.rows
                        keyField: "id"
                    }

                    delegate: FoundRow {
                        id: found
                        required property string json
                        property real lastY: 0

                        objectName: "searchKind-" + found.kind.id
                        width: groups.width
                        client: root.client
                        kind: JSON.parse(found.json)
                        words: root.searched
                        playingId: root.playingId
                        silent: root.failed

                        onActivated: item => root.itemActivated(found.kind.kind, item.publicId || "", item)
                        onActiveFocusChanged: if (found.activeFocus) root.lastRow = found
                        onIsInPlaceChanged: Qt.callLater(root.keepFocus)
                        // A slower kind above it moves no row away under the focus.
                        onYChanged: {
                            if (found.activeFocus) results.contentY += found.y - found.lastY;
                            found.lastY = found.y;
                        }
                    }

                    onItemAdded: Qt.callLater(root.takeKinds)
                    onItemRemoved: (index, item) => { root.kinds = root.kinds.filter(row => row !== item); }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (keyboard.type(event)) {
            event.accepted = true;
        } else if (root.isInResults && (event.key === Qt.Key_Up || event.key === Qt.Key_Down)) {
            root.moveBetweenRows(event.key === Qt.Key_Down ? 1 : -1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Right && keyboard.activeFocus) {
            event.accepted = root.moveRight();
        } else if (event.key === Qt.Key_Left && !keyboard.activeFocus) {
            keyboard.focusInitial();
            event.accepted = true;
        }
    }
}
