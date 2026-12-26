import QtQuick

/** Finds the gap between the rows of `view` that a dragged pointer is at, and scrolls the list while it is at an edge. */
Timer {
    id: root
    required property ListView view
    /** 0 is above the first row; -1 while nothing is dragged over the list. */
    property int gap: -1
    property real pointerY: 0
    readonly property int edge: 24

    interval: 16
    repeat: true

    /** The pointer is at `y`, from the top of the view. */
    function follow(y) {
        root.pointerY = y;
        root.locate();
        root.start();
    }

    /** The gap it was at last. */
    function leave() {
        const gap = root.gap;
        root.stop();
        root.gap = -1;
        return gap;
    }

    function locate() {
        const view = root.view;
        if (view.count === 0) {
            root.gap = 0;
            return;
        }
        const y = view.contentY + root.pointerY;
        // Between two rows there is a space, which belongs to the row above.
        const index = view.indexAt(1, y) >= 0 ? view.indexAt(1, y) : view.indexAt(1, y - view.spacing);
        const item = index >= 0 ? view.itemAtIndex(index) : null;
        if (item) root.gap = y > item.y + item.height / 2 ? index + 1 : index;
        else root.gap = y <= view.originY ? 0 : view.count;
    }

    onTriggered: {
        const view = root.view;
        const step = root.pointerY < root.edge ? -8 : (root.pointerY > view.height - root.edge ? 8 : 0);
        const y = Math.max(view.originY, Math.min(view.originY + view.contentHeight - view.height, view.contentY + step));
        if (step === 0 || y === view.contentY || view.contentHeight <= view.height) return;
        view.contentY = y;
        root.locate();
    }
}
