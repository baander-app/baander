import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "musicHomeScreen"
    property var homeModel: null

    readonly property string modelState: homeModel && homeModel.state ? homeModel.state : "loading"
    readonly property string errorMessage: homeModel && homeModel.errorMessage ? homeModel.errorMessage : ""
    readonly property var visibleRows: {
        const rows = homeModel && homeModel.rows ? homeModel.rows : [];
        const out = [];
        for (let i = 0; i < rows.length; ++i) {
            const row = rows[i];
            if (row && row.items && row.items.length > 0) out.push(row);
        }
        return out;
    }
    readonly property bool ready: effectiveState === "ready"
    readonly property string effectiveState: modelState === "ready" && visibleRows.length === 0
        ? "emptyHome" : modelState

    property int currentRowIndex: 0
    property int headerIndex: 0

    property alias headerBar: headerBar
    property alias headerRepeater: headerRepeater
    property alias rowsFlickable: rowsFlickable
    property alias rowsColumn: rowsColumn
    property alias rowRepeater: rowRepeater
    property alias stateView: stateView

    signal gridRequested(string kind)
    signal itemActivated(string kind, string publicId, var item)

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function focusRow(index, column) {
        if (rowRepeater.count === 0) {
            root.forceActiveFocus();
            return;
        }
        const clampedRow = Math.max(0, Math.min(rowRepeater.count - 1, index));
        root.currentRowIndex = clampedRow;
        const row = rowRepeater.itemAt(clampedRow);
        if (!row) return;
        const target = column >= 0 ? column : row.currentIndex;
        row.focusItem(target);
        root.ensureRowVisible(clampedRow);
    }

    function focusHeader(index) {
        if (headerRepeater.count === 0) return;
        const clamped = Math.max(0, Math.min(headerRepeater.count - 1, index));
        root.headerIndex = clamped;
        const button = headerRepeater.itemAt(clamped);
        if (button) button.forceActiveFocus();
    }

    function ensureRowVisible(index) {
        const row = rowRepeater.itemAt(index);
        if (!row) return;
        const top = row.y;
        const bottom = top + row.height;
        let y = rowsFlickable.contentY;
        const margin = Theme.space.md;
        if (top - margin < y) y = Math.max(0, top - margin);
        else if (bottom + margin > y + rowsFlickable.height) y = bottom + margin - rowsFlickable.height;
        const maxY = Math.max(0, rowsFlickable.contentHeight - rowsFlickable.height);
        rowsFlickable.contentY = Math.max(0, Math.min(maxY, y));
    }

    function focusInitial() {
        if (ready) focusRow(0, 0);
        else stateView.focusInitial();
    }

    function saveState() {
        const rowStates = [];
        for (let i = 0; i < rowRepeater.count; ++i) {
            const row = rowRepeater.itemAt(i);
            if (row) rowStates.push({ currentIndex: row.currentIndex, contentX: row.flickable.contentX });
        }
        const active = root.Window.activeFocusItem;
        const row = rowRepeater.itemAt(root.currentRowIndex);
        return {
            currentRowIndex: root.currentRowIndex,
            rowColumn: row ? row.currentIndex : 0,
            focusHeader: root.ready && isDescendant(active, headerBar),
            headerIndex: root.headerIndex,
            contentY: rowsFlickable.contentY,
            rowStates: rowStates
        };
    }

    function restoreState(state) {
        if (!state) return;
        if (!root.ready) {
            stateView.focusInitial();
            return;
        }
        if (state.focusHeader) {
            focusHeader(state.headerIndex || 0);
            if (state.rowStates) {
                for (let i = 0; i < Math.min(rowRepeater.count, state.rowStates.length); ++i) {
                    const row = rowRepeater.itemAt(i);
                    const saved = state.rowStates[i];
                    if (row && saved) {
                        row.currentIndex = saved.currentIndex || 0;
                        row.flickable.contentX = saved.contentX || 0;
                    }
                }
            }
            return;
        }
        if (state.rowStates) {
            for (let i = 0; i < Math.min(rowRepeater.count, state.rowStates.length); ++i) {
                const row = rowRepeater.itemAt(i);
                const saved = state.rowStates[i];
                if (row && saved) {
                    row.currentIndex = saved.currentIndex || 0;
                    row.flickable.contentX = saved.contentX || 0;
                }
            }
        }
        focusRow(state.currentRowIndex || 0, state.rowColumn || 0);
        const maxY = Math.max(0, rowsFlickable.contentHeight - rowsFlickable.height);
        rowsFlickable.contentY = Math.max(0, Math.min(maxY, state.contentY || 0));
    }

    onCurrentRowIndexChanged: {
        if (root.ready && rowRepeater.count > 0) ensureRowVisible(currentRowIndex);
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Row {
        id: headerBar
        objectName: "musicHomeHeader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: Theme.row.listHeight
        spacing: Theme.space.sm
        visible: root.ready

        TypeText {
            width: Theme.tile.squareWidth
            height: Theme.row.listHeight
            text: "Music"
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            verticalAlignment: Text.AlignVCenter
        }

        Repeater {
            id: headerRepeater
            model: [
                { id: "albums", label: "Albums A–Z" },
                { id: "artists", label: "Artists A–Z" },
                { id: "playlists", label: "Playlists A–Z" }
            ]

            delegate: FocusButton {
                id: gridButton
                objectName: "musicGridButton-" + modelData.id
                height: Theme.row.listHeight
                text: modelData.label
                variant: "secondary"
                onActivated: root.gridRequested(modelData.id)
                onActiveFocusChanged: {
                    if (activeFocus) root.headerIndex = index;
                }
            }
        }
    }

    Flickable {
        id: rowsFlickable
        objectName: "musicHomeFlickable"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerBar.visible ? headerBar.bottom : parent.top
        anchors.topMargin: headerBar.visible ? Theme.space.md : 0
        anchors.bottom: parent.bottom
        visible: root.ready
        clip: true
        interactive: false
        contentWidth: width
        contentHeight: rowsColumn.height + 2 * Theme.space.md

        Column {
            id: rowsColumn
            x: 0
            y: Theme.space.md
            width: rowsFlickable.width
            spacing: Theme.row.gap

            Repeater {
                id: rowRepeater
                model: root.visibleRows

                delegate: MediaRow {
                    id: rowItem
                    objectName: "musicRow-" + (modelData.id || index)
                    width: rowsColumn.width
                    title: modelData.title || ""
                    model: modelData.items || []
                    tileKind: modelData.tileKind || "square"

                    onActivated: function(index, item) {
                        root.currentRowIndex = rowItem.rowIndex;
                        const kind = item && item.kind ? item.kind : "album";
                        const publicId = item && item.publicId ? item.publicId : "";
                        root.itemActivated(kind, publicId, item);
                    }
                    onActiveFocusChanged: {
                        if (activeFocus) root.currentRowIndex = rowItem.rowIndex;
                    }

                    readonly property int rowIndex: index
                }
            }
        }
    }

    ListState {
        id: stateView
        objectName: "musicHomeState"
        anchors.fill: parent
        visible: !root.ready
        state: root.effectiveState
        message: (root.effectiveState === "serverUnreachable" || root.effectiveState === "rowError")
            && root.errorMessage.length > 0 ? root.errorMessage : ""
        onRetryRequested: {
            if (root.homeModel && typeof root.homeModel.reload === "function") root.homeModel.reload();
        }
        onActionTriggered: root.gridRequested("albums")
    }

    Keys.onPressed: function(event) {
        const key = event.key;
        if (key === Qt.Key_Escape || key === Qt.Key_Back) return;
        if (!root.ready) return;
        const active = root.Window.activeFocusItem;
        if (isDescendant(active, headerBar)) {
            if (key === Qt.Key_Left) {
                focusHeader(root.headerIndex - 1);
                event.accepted = true;
            } else if (key === Qt.Key_Right) {
                focusHeader(root.headerIndex + 1);
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                focusRow(0, 0);
                event.accepted = true;
            } else if (key === Qt.Key_Up) {
                event.accepted = true;
            }
        } else if (isDescendant(active, rowsFlickable)) {
            const row = rowRepeater.itemAt(root.currentRowIndex);
            if (key === Qt.Key_Up) {
                if (root.currentRowIndex > 0) {
                    focusRow(root.currentRowIndex - 1, row ? row.currentIndex : 0);
                } else {
                    focusHeader(Math.min(root.headerIndex, headerRepeater.count - 1));
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (root.currentRowIndex + 1 < rowRepeater.count) {
                    focusRow(root.currentRowIndex + 1, row ? row.currentIndex : 0);
                }
                event.accepted = true;
            }
        }
    }
}
