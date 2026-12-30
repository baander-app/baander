import QtQuick
import Baander.Theme

/**
 * A start page: its title with the ways to the whole library beside it, and rows of tiles below, which run on to the
 * edges of the screen. What could not be read is said once for the whole page, and the rows that are there stay.
 */
FocusScope {
    id: root
    property string title: ""
    /** The ways to the whole library, objects with `id` and `label`. They stand below a title that leaves them no room. */
    property var ways: []
    /** Objects with `id`, `title`, `shape` (see TileSize) and `items`, each of which is what a MediaTile shows. */
    property var rows: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    /** What the page says when there is nothing in the library. */
    property string emptyHeading: ""
    property string emptyMessage: ""
    /** One of the ways that fills an empty page, which then has it as its button. */
    property string emptyWay: ""
    /** See MediaRow. */
    property string playingId: ""
    /** What there is to say below the rows, such as what is still on its way. */
    property string note: ""

    /** The row that had the focus last, to which the way back from the rail leads. */
    property int currentRow: 0

    readonly property bool showsState: root.rows.length === 0
    readonly property string stateName: root.loading ? "loading" : root.serverUnreachable ? "serverUnreachable"
        : root.errorMessage.length > 0 ? "rowError" : root.emptyWay.length > 0 ? "noResults" : "emptyHome"
    readonly property bool isEmpty: root.stateName === "emptyHome" || root.stateName === "noResults"
    /** Some of the page is there, and some could not be read. */
    readonly property bool showsProblem: !root.showsState && !root.loading && (root.serverUnreachable || root.errorMessage.length > 0)
    /** Without rows, the ways would take the focus from the first tile that comes. */
    readonly property bool showsWays: !root.showsState && root.ways.length > 0

    readonly property alias titleText: titleLabel
    readonly property alias wayRepeater: wayButtons
    readonly property alias rowRepeater: rowRepeater
    readonly property alias stateView: stateView
    readonly property alias retryButton: retryButton
    readonly property alias flickable: page

    signal wayOpened(string id)
    signal activated(string rowId, int index, var item)
    signal refreshRequested()
    /** See MediaRow. */
    signal endNeared(string rowId)

    function rowAt(index: int): MediaRow {
        return rowRepeater.itemAt(index) as MediaRow;
    }

    /** The row with the focus, -1 while something above the rows has it. */
    function focusedRow(): int {
        for (let i = 0; i < rowRepeater.count; ++i) {
            if (root.rowAt(i)?.activeFocus) return i;
        }
        return -1;
    }

    function focusedWay(): int {
        for (let i = 0; i < wayButtons.count; ++i) {
            if (wayButtons.itemAt(i)?.activeFocus) return i;
        }
        return -1;
    }

    function focusInitial() {
        if (root.showsState) stateView.focusInitial();
        else root.focusRow(root.currentRow);
    }

    /** Gives a tile of the row the focus, without `tile` the one that had it last. */
    function focusRow(index, tile) {
        const row = root.rowAt(Math.max(0, Math.min(rowRepeater.count - 1, index)));
        if (!row) return;
        row.focusItem(tile ?? row.currentIndex);
        root.showRow(row);
    }

    function focusWay(index) {
        const way = wayButtons.itemAt(Math.max(0, Math.min(wayButtons.count - 1, index)));
        if (way) root.focusAbove(way);
    }

    function focusAbove(button) {
        button.forceActiveFocus();
        root.scrollTo(0);
    }

    function showRow(row) {
        root.scrollTo(row === root.rowAt(0) ? 0 : row.y);
    }

    function scrollTo(y) {
        const from = page.contentY;
        page.contentY = Math.max(0, Math.min(page.contentHeight - page.height, y));
        glide.movedY(page.contentY - from);
    }

    /** The middle of what has the focus, measured from the left side of the page. */
    function focusedX(): real {
        const item = root.Window.activeFocusItem;
        return item ? item.mapToItem(root, item.width / 2, 0).x : 0;
    }

    /** The tile of a row that lies nearest to a place, as far as the row is scrolled. */
    function tileNear(row, x) {
        return Math.max(0, Math.min(row.count - 1, Math.round((x + row.flickable.contentX - row.tileSize.width / 2) / row.step)));
    }

    function wayNear(x): int {
        let nearest = 0, distance = Infinity;
        for (let i = 0; i < wayButtons.count; ++i) {
            const way = wayButtons.itemAt(i);
            const away = Math.abs(way.mapToItem(root, way.width / 2, 0).x - x);
            if (away < distance) [nearest, distance] = [i, away];
        }
        return nearest;
    }

    function move(down) {
        const row = root.focusedRow();
        const x = root.focusedX();
        if (down) {
            if (row < 0 && !retryButton.activeFocus && root.showsProblem) root.focusAbove(retryButton);
            else if (row + 1 < rowRepeater.count) root.focusRow(row + 1, root.tileNear(root.rowAt(row + 1), x));
        } else if (row > 0) {
            root.focusRow(row - 1, root.tileNear(root.rowAt(row - 1), x));
        } else if (row === 0 && root.showsProblem) {
            root.focusAbove(retryButton);
        } else if ((row === 0 || retryButton.activeFocus) && root.showsWays) {
            root.focusWay(root.wayNear(x));
        }
    }

    function saveState() {
        const rows = {};
        for (let i = 0; i < rowRepeater.count; ++i) rows[root.rows[i].id] = root.rowAt(i).saveState();
        return { contentY: page.contentY, row: root.rows[root.focusedRow()]?.id ?? "", way: root.focusedWay(), rows: rows };
    }

    function restoreState(state) {
        if (!state || root.showsState) return root.focusInitial();
        for (let i = 0; i < rowRepeater.count; ++i) {
            const row = state.rows[root.rows[i].id];
            if (row) root.rowAt(i).restorePosition(row);
        }
        if (state.way >= 0 && root.showsWays) return root.focusWay(state.way);
        root.focusRow(Math.max(0, root.rows.findIndex(row => row.id === state.row)));
        root.scrollTo(state.contentY);
        glide.settle();
    }

    /** What had the focus may be gone with the news, and then the nearest gets it. */
    function keepFocus() {
        if (!root.visible || !root.activeFocus) return;
        if (root.showsState) return stateView.focusInitial();
        // An item that is hidden keeps the focus.
        const isAbove = root.showsWays && root.focusedWay() >= 0 || root.showsProblem && retryButton.activeFocus;
        if (!isAbove && root.focusedRow() < 0) root.focusRow(root.currentRow);
    }

    onRowsChanged: Qt.callLater(root.keepFocus)
    onStateNameChanged: Qt.callLater(root.keepFocus)
    onShowsProblemChanged: Qt.callLater(root.keepFocus)

    Glide { id: glide; limit: page.height }

    Flickable {
        id: page
        objectName: "startPageRows"
        y: -Theme.safeArea.vertical
        width: root.width + Theme.safeArea.horizontal
        height: root.height + 2 * Theme.safeArea.vertical
        clip: true
        // The page moves the focus and scrolls by itself.
        interactive: false
        contentWidth: width
        contentHeight: content.y + content.height + Theme.safeArea.vertical

        Column {
            id: content
            y: Theme.safeArea.vertical
            width: root.width
            transform: glide

            Item {
                id: head
                readonly property int gap: Theme.space.sm
                readonly property int room: head.width - 2 * Theme.space.md
                /** The ways stand at the right of the title. */
                readonly property bool isOneLine: titleLabel.implicitWidth + Theme.space.lg + ways.wanted <= head.room
                width: content.width
                height: !root.showsWays ? Math.max(Theme.row.listHeight, titleLabel.height)
                    : head.isOneLine ? Math.max(ways.height, titleLabel.height) : titleLabel.height + head.gap + ways.height

                TypeText {
                    id: titleLabel
                    objectName: "startPageTitle"
                    x: Theme.space.md
                    y: head.isOneLine || !root.showsWays ? Math.round((head.height - height) / 2) : 0
                    width: root.showsWays && head.isOneLine ? titleLabel.implicitWidth : head.room
                    text: root.title
                    typeRole: Theme.text.titleLg
                    wrapMode: head.isOneLine ? Text.NoWrap : Text.Wrap
                    maximumLineCount: 2
                    Accessible.role: Accessible.Heading
                    Accessible.name: root.title
                }

                Flow {
                    id: ways
                    /** The width of all of them side by side. */
                    property real wanted: 0
                    visible: root.showsWays
                    x: Theme.space.md + (head.isOneLine ? head.room - width : 0)
                    y: head.isOneLine ? Math.round((head.height - height) / 2) : titleLabel.height + head.gap
                    width: Math.min(ways.wanted, head.room)
                    spacing: head.gap

                    function measure() {
                        let sum = -ways.spacing;
                        for (let i = 0; i < wayButtons.count; ++i) sum += (wayButtons.itemAt(i)?.implicitWidth ?? 0) + ways.spacing;
                        ways.wanted = Math.max(0, Math.ceil(sum));
                    }

                    Repeater {
                        id: wayButtons
                        model: root.ways
                        onItemAdded: ways.measure()
                        onItemRemoved: Qt.callLater(() => ways?.measure())

                        FocusButton {
                            required property var modelData
                            objectName: "way-" + modelData.id
                            text: modelData.label
                            onImplicitWidthChanged: ways.measure()
                            onActivated: root.wayOpened(modelData.id)
                        }
                    }
                }
            }

            Item { width: 1; height: Theme.space.lg }

            Item {
                visible: root.showsProblem
                width: content.width
                height: retryButton.height + Theme.space.sm

                TypeText {
                    id: problemLabel
                    x: Theme.space.md
                    width: Math.min(implicitWidth, content.width - 2 * Theme.space.md - retryButton.width - Theme.space.md)
                    height: retryButton.height
                    text: root.errorMessage || "The server cannot be reached."
                    typeRole: Theme.text.body
                    color: Theme.color.mutedForeground
                    wrapMode: Text.Wrap
                    maximumLineCount: 2
                }

                FocusButton {
                    id: retryButton
                    objectName: "startPageRetry"
                    x: problemLabel.x + problemLabel.width + Theme.space.md
                    text: "Try again"
                    onActivated: root.refreshRequested()
                }
            }

            Repeater {
                id: rowRepeater
                // By number, so that a row which is read again keeps its tiles' place and the focus.
                model: root.rows.length

                MediaRow {
                    id: line
                    required property int index
                    readonly property var row: root.rows[line.index] ?? ({})
                    onRowChanged: {
                        line.listId = line.row.id ?? "";
                        line.model = line.row.items ?? [];
                    }
                    objectName: "startPageRow-" + (line.row.id ?? line.index)
                    width: content.width
                    title: line.row.title ?? ""
                    tileKind: line.row.shape ?? "square"
                    onActiveFocusChanged: if (activeFocus) root.currentRow = line.index
                    onActivated: function(index, item) { root.activated(line.row.id, index, item); }
                    onEndNeared: root.endNeared(line.row.id ?? "")
                    playingId: root.playingId
                }
            }

            TypeText {
                objectName: "startPageNote"
                x: Theme.space.md
                width: content.width - 2 * Theme.space.md
                visible: !root.showsState && text.length > 0
                topPadding: Theme.space.sm
                text: root.note
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                wrapMode: Text.Wrap
            }
        }
    }

    ListState {
        id: stateView
        objectName: "startPageState"
        y: head.height + Theme.space.md
        width: root.width
        height: root.height - y
        visible: root.showsState
        state: root.stateName
        heading: root.isEmpty ? root.emptyHeading : ""
        message: root.isEmpty ? root.emptyMessage : root.stateName === "rowError" ? root.errorMessage : ""
        actionText: root.isEmpty ? root.ways.find(way => way.id === root.emptyWay)?.label ?? "" : ""
        tileKind: "square"
        onRetryRequested: root.refreshRequested()
        onActionTriggered: root.wayOpened(root.emptyWay)
    }

    Keys.onPressed: function(event) {
        if (root.showsState) return;
        const way = root.focusedWay();
        const step = event.key === Qt.Key_Left ? -1 : event.key === Qt.Key_Right ? 1 : 0;
        if (event.key === Qt.Key_Up || event.key === Qt.Key_Down) root.move(event.key === Qt.Key_Down);
        else if (step !== 0 && way >= 0 && way + step >= 0 && way + step < wayButtons.count) root.focusWay(way + step);
        else return;
        event.accepted = true;
    }
}
