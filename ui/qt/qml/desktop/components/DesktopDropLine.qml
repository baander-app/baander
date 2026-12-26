import QtQuick
import Baander.DesktopTheme

/** The line between two rows of a list where a drop puts what is dragged. It lies over the view of `tracker`. */
Rectangle {
    id: root
    objectName: "dropLine"
    required property DesktopDropTracker tracker

    visible: root.tracker.gap >= 0
    y: {
        const view = root.tracker.view;
        const last = root.tracker.gap >= view.count;
        const item = root.tracker.gap >= 0 ? view.itemAtIndex(last ? view.count - 1 : root.tracker.gap) : null;
        return item ? Math.max(0, item.y + (last ? item.height : 0) - view.contentY - 1) : 0;
    }
    width: root.tracker.view.width
    height: 2
    radius: 1
    color: DesktopTheme.color.primary
}
