import QtQuick
import Baander.Theme
import Baander.Components

/** Stands below a list of which a part could not be read: why, and the way to read on. */
FocusScope {
    id: root
    /** See MissingPart. */
    property alias reads: missing.reads

    readonly property alias isNeeded: missing.isNeeded
    readonly property alias label: line.label
    readonly property alias button: line.button

    /** It is no longer needed, and what it had of the page is free. */
    signal gone()

    function focusInitial() {
        line.focusInitial();
    }

    visible: root.isNeeded
    height: root.isNeeded ? line.height + Theme.space.sm : 0
    onIsNeededChanged: if (!root.isNeeded) root.gone()

    MissingPart { id: missing }

    RetryLine {
        id: line
        objectName: "readOn"
        y: Theme.space.sm
        width: root.width
        text: missing.text
        onRetryRequested: missing.readOn()
    }
}
