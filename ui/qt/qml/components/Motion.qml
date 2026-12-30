pragma Singleton
import QtQuick

/** How long the TV mode's transitions take, in milliseconds. Whoever asked the system for less motion gets none. */
QtObject {
    property bool reduced: Application.styleHints.accessibility.motionPreference === Qt.MotionPreference.ReducedMotion
    /** Focus, scrolling, and what appears or goes. */
    readonly property int move: reduced ? 0 : 120
}
