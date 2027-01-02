import QtQuick

/**
 * Buttons in even columns, three in one row and four in two. A column whose words need more than that takes it from the
 * others, and where all of them do there is a column less.
 */
Item {
    id: root
    property real rowSpacing: 8
    readonly property real gap: 8
    readonly property var buttons: Array.from(root.children).filter(item => item.visible && item.implicitWidth > 0)
    /** The width of each column. */
    readonly property var columns: {
        for (let count = root.buttons.length % 3 === 0 ? 3 : 2; count > 1; --count) {
            const room = root.width - (count - 1) * root.gap;
            const needed = Array.from({ length: count }, (_, column) =>
                Math.max(0, ...root.buttons.filter((_, at) => at % count === column).map(button => button.implicitWidth)));
            if (needed.reduce((sum, width) => sum + width, 0) > room) continue;
            // What a wide column takes leaves the others a smaller share, which can be too small for another one then.
            let share = Math.floor(room / count);
            for (let pass = 0; pass < count; ++pass) {
                const wide = needed.filter(width => width > share);
                share = Math.floor((room - wide.reduce((sum, width) => sum + width, 0)) / Math.max(1, count - wide.length));
            }
            return needed.map(width => Math.max(width, share));
        }
        return [root.width];
    }
    readonly property real rowHeight: Math.max(0, ...root.buttons.map(button => button.implicitHeight))

    implicitHeight: {
        const rows = Math.ceil(root.buttons.length / root.columns.length);
        return rows * root.rowHeight + Math.max(0, rows - 1) * root.rowSpacing;
    }
    height: implicitHeight

    onColumnsChanged: root.place()
    onRowHeightChanged: root.place()
    onRowSpacingChanged: root.place()

    function place() {
        root.buttons.forEach((button, at) => {
            const column = at % root.columns.length;
            button.width = root.columns[column];
            button.x = root.columns.slice(0, column).reduce((sum, width) => sum + width + root.gap, 0);
            button.y = Math.floor(at / root.columns.length) * (root.rowHeight + root.rowSpacing);
        });
    }
}
