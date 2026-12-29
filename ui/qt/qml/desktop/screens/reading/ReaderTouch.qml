import QtQuick

/** Tells what the fingers on the reader do, in the words of the client core. A mouse goes through it. */
MultiPointTouchArea {
    id: root

    /** `phase` is `down`, `move`, `up` or `cancel`. */
    signal touched(string phase, var points)

    mouseEnabled: false
    onPressed: points => root.touched("down", points)
    onUpdated: points => root.touched("move", points)
    onReleased: points => root.touched("up", points)
    onCanceled: points => root.touched("cancel", points)
}
