pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme

/** A line with a handle at a share of it, from 0 to 1, which the pointer moves. The part up to `loaded` is lighter than the rest. */
Item {
    id: root
    property real share: 0
    property real loaded: 0

    signal movedTo(real share)
    signal letGo()
    signal givenUp()

    readonly property real end: root.width * Math.max(0, Math.min(1, root.share))

    component Part: Rectangle {
        y: (root.height - height) / 2
        height: 8
        radius: height / 2
    }

    implicitHeight: 28

    Part {
        width: root.width
        color: Theme.color.inputBoundary
    }

    Part {
        width: root.width * Math.max(0, Math.min(1, root.loaded))
        color: Theme.color.foreground
        opacity: 0.4
    }

    Part {
        width: root.end
        color: Theme.color.primary
    }

    Rectangle {
        x: root.end - width / 2
        y: (root.height - height) / 2
        width: 28
        height: width
        radius: width / 2
        color: Theme.color.foreground
        border.color: Theme.color.primary
        border.width: 4
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        // The line is thin, and a press a little above or below it is meant for it too.
        anchors.topMargin: -Theme.space.md
        anchors.bottomMargin: -Theme.space.md
        cursorShape: Qt.PointingHandCursor
        preventStealing: true
        onPressed: function(mouse) { root.movedTo(pointer.shareAt(mouse.x)); }
        onPositionChanged: function(mouse) { root.movedTo(pointer.shareAt(mouse.x)); }
        onReleased: root.letGo()
        onCanceled: root.givenUp()

        function shareAt(x: real): real {
            return Math.max(0, Math.min(1, x / Math.max(1, root.width)));
        }
    }
}
