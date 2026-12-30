import QtQuick

/**
 * Lets what a view shows glide to where the view has scrolled already. The view itself is at its end at once, so that the
 * item which gets the focus exists, and this moves the drawing alone. Set it as the `transform` of the view's contents.
 */
Translate {
    id: root
    /** Further than this the view jumps, because the items between are not there. */
    property real limit: 0

    function movedX(by: real) {
        root.start(across, root.x, by);
    }

    function movedY(by: real) {
        root.start(down, root.y, by);
    }

    /** What was scrolled last is there at once, as after a new list. */
    function settle() {
        across.stop();
        down.stop();
        root.x = 0;
        root.y = 0;
    }

    function start(animation: NumberAnimation, left: real, by: real) {
        if (by === 0) return;
        const from = left + by;
        animation.stop();
        if (Motion.move === 0 || Math.abs(from) > root.limit) {
            root[animation.property] = 0;
            return;
        }
        animation.from = from;
        animation.start();
    }

    readonly property NumberAnimation across: NumberAnimation {
        target: root
        property: "x"
        to: 0
        duration: Motion.move
        easing.type: Easing.OutCubic
    }
    readonly property NumberAnimation down: NumberAnimation {
        target: root
        property: "y"
        to: 0
        duration: Motion.move
        easing.type: Easing.OutCubic
    }
}
