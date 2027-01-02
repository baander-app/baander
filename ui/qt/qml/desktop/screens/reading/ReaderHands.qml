import QtQuick

/** Hands on what a mouse, a touch pad or a finger does on the pages, in the words of the client core. */
Item {
    id: root
    /** The shape of the mouse pointer for what lies under it: `text`, `pointer`, `hand` or `arrow`. */
    property string pointer: "arrow"
    /** Whether the wheel without Ctrl is left to what scrolls below. */
    property bool leavesWheel: false

    readonly property alias mouse: mouse

    /** Asks the open reader for `name` with these parameters. */
    signal acted(string name, var parameters)

    function touch(phase, id, x, y, isMouse) {
        console.log("T", Date.now() % 100000, "hands", phase, id, x, y, isMouse);
        root.acted("touch", { phase: phase, id: id, x: x, y: y, time: Date.now(), mouse: isMouse });
    }

    function followFingers(phase, points) {
        for (const point of points) root.touch(phase, point.pointId + 1, point.x, point.y, false);
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        // A list below would take the press for a movement of its own.
        preventStealing: true
        // While it is pressed, the pointer keeps the shape of what it was pressed on.
        cursorShape: root.pointer === "text" ? Qt.IBeamCursor : root.pointer === "pointer" ? Qt.PointingHandCursor
            : root.pointer !== "hand" ? Qt.ArrowCursor : mouse.pressed ? Qt.ClosedHandCursor : Qt.OpenHandCursor
        onPressed: event => root.touch("down", 0, event.x, event.y, true)
        onPositionChanged: event => root.touch("move", 0, event.x, event.y, true)
        onReleased: event => root.touch("up", 0, event.x, event.y, true)
        onCanceled: root.touch("cancel", 0, 0, 0, true)
        onWheel: event => {
            const zooms = (event.modifiers & Qt.ControlModifier) !== 0;
            event.accepted = zooms || !root.leavesWheel;
            if (!event.accepted) return;
            // A touch pad says how far it went. A notch of a wheel is 120, and goes as far as in a browser.
            const precise = event.pixelDelta.x !== 0 || event.pixelDelta.y !== 0;
            const by = precise ? event.pixelDelta : Qt.point(event.angleDelta.x / 1.2, event.angleDelta.y / 1.2);
            root.acted("wheel", { x: event.x, y: event.y, right: -by.x, down: -by.y, zooms: zooms, time: Date.now() });
        }
    }

    PinchHandler {
        target: null
        // Two fingers on the screen are those of the touch area.
        acceptedDevices: PointerDevice.TouchPad
        onScaleChanged: delta => root.acted("zoom", { factor: delta, x: centroid.position.x, y: centroid.position.y })
    }

    ReaderTouch {
        anchors.fill: parent
        onTouched: (phase, points) => root.followFingers(phase, points)
    }
}
