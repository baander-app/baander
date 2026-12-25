import QtQuick
import Baander.DesktopTheme

/** The columns of the song list: which are shown, their order and widths, as this device keeps them for the account. */
QtObject {
    id: root
    /** The `DesktopViewMemory` of the page. */
    property var memory: null
    /** The room the shown columns share. */
    property real availableWidth: 0

    readonly property var all: [
        { id: "#", label: "#", width: 40 },
        { id: "title", label: "Title", width: 300, sortField: "title" },
        { id: "artist", label: "Artist", width: 150, sortField: "artist" },
        { id: "album", label: "Album", width: 150, sortField: "album" },
        { id: "year", label: "Year", width: 60, sortField: "year" },
        { id: "genre", label: "Genre", width: 120 },
        { id: "duration", label: "Time", width: 64 },
        { id: "bitrate", label: "Bitrate", width: 90 },
        { id: "format", label: "Format", width: 80 },
        { id: "createdAt", label: "Date Added", width: 120, sortField: "added" }
    ]
    readonly property real minimumWidth: DesktopTheme.scaled(40)
    readonly property real maximumWidth: DesktopTheme.scaled(600)

    property var order: root.all.map(column => column.id)
    property var visibleIds: ["#", "title", "artist", "album", "year", "duration"]
    /** Pixels at the normal text size by column ID, for the columns whose width was changed. */
    property var widths: ({})

    /** The shown columns in their order. */
    readonly property var shown: root.order.filter(id => root.visibleIds.indexOf(id) >= 0)
        .map(id => root.all.find(column => column.id === id))
    /** Pixels by ID of the shown columns; columns too wide for the room shrink in proportion. */
    readonly property var fitted: root.fit(root.shown, root.availableWidth)

    Component.onCompleted: {
        const kept = root.memory ? root.memory.recall("songColumns", null) : null;
        if (kept === null) return;
        const known = root.all.map(column => column.id);
        const order = root.arrayOf(kept.order).filter(id => known.indexOf(id) >= 0);
        root.order = order.concat(known.filter(id => order.indexOf(id) < 0));
        root.visibleIds = root.arrayOf(kept.visible).filter(id => known.indexOf(id) >= 0);
        root.widths = kept.widths || {};
    }

    function arrayOf(value) { return Array.isArray(value) ? value : []; }

    function save() {
        if (root.memory) {
            root.memory.remember("songColumns", { order: root.order, visible: root.visibleIds, widths: root.widths });
        }
    }

    function widthOf(column) {
        const width = (Number(root.widths[column.id]) || column.width) * DesktopTheme.textScale;
        return Math.max(root.minimumWidth, Math.min(root.maximumWidth, width));
    }

    /** The width below which a column does not shrink while others can. */
    function floorOf(column) {
        return Math.min(root.widthOf(column), DesktopTheme.scaled(column.id === "#" ? 40 : 60));
    }

    function fit(columns, room) {
        const sum = values => values.reduce((total, value) => total + value, 0);
        const wanted = columns.map(column => root.widthOf(column));
        const floors = columns.map(column => root.floorOf(column));
        const total = sum(wanted);
        const floor = sum(floors);
        const result = {};
        columns.forEach(function(column, index) {
            if (total <= room) result[column.id] = wanted[index];
            else if (room <= floor) result[column.id] = room * floors[index] / floor;
            else result[column.id] = floors[index] + (wanted[index] - floors[index]) * (room - floor) / (total - floor);
        });
        return result;
    }

    function toggle(id) {
        root.visibleIds = root.visibleIds.indexOf(id) >= 0
            ? root.visibleIds.filter(shown => shown !== id) : root.visibleIds.concat([id]);
        root.save();
    }

    /** Moves a shown column to another place among the shown ones. The hidden ones follow the last of them. */
    function move(id, place) {
        const ids = root.shown.map(column => column.id);
        const from = ids.indexOf(id);
        const to = Math.max(0, Math.min(ids.length - 1, place));
        if (from < 0 || from === to) return;
        ids.splice(to, 0, ids.splice(from, 1)[0]);
        root.order = ids.concat(root.order.filter(other => ids.indexOf(other) < 0));
        root.save();
    }

    /**
     * Widens or narrows a column by `change` pixels from the widths in `start`. Once the row is full, the columns after
     * it give way, so its edge stays below the pointer. `save()` keeps the result.
     */
    function resize(id, start, change) {
        const next = Object.assign({}, start);
        next[id] = Math.max(root.minimumWidth, Math.min(root.maximumWidth, start[id] + change));
        let excess = root.shown.reduce((total, column) => total + next[column.id], 0) - root.availableWidth;
        for (const column of root.shown.slice(root.shown.findIndex(column => column.id === id) + 1)) {
            const given = Math.max(0, Math.min(excess, next[column.id] - root.floorOf(column)));
            next[column.id] -= given;
            excess -= given;
        }
        next[id] = Math.max(root.minimumWidth, next[id] - Math.max(0, excess));
        const kept = Object.assign({}, root.widths);
        for (const column in next) kept[column] = next[column] / DesktopTheme.textScale;
        root.widths = kept;
    }
}
