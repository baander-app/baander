import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Stands below a list of which a part could not be read: why, and the way to read on. The client core also reads on by
 * itself once the server answers.
 */
FocusScope {
    id: root
    /** The ClientReads whose rows the page shows. */
    property var reads: []

    readonly property var failed: root.reads.filter(read => read.moreError.length > 0)
    readonly property bool loading: root.reads.some(read => read.loadingMore)
    readonly property int count: root.reads.reduce((sum, read) => sum + read.rows.length, 0)
    /** Something is missing. The core forgets an error at each new attempt, and this stays until one has succeeded. */
    property bool isNeeded: false
    /** Why, until more has come or somebody asks for it. */
    property string problem: ""

    readonly property alias label: label
    readonly property alias button: button

    /** It is no longer needed, and what it had of the page is free. */
    signal gone()

    function focusInitial() {
        button.forceActiveFocus();
    }

    function settle() {
        if (root.failed.length > 0) {
            root.problem = root.failed[0].moreError;
            root.isNeeded = true;
        } else if (!root.loading) {
            root.isNeeded = false;
        }
    }

    visible: root.isNeeded
    height: root.isNeeded ? button.height + Theme.space.sm : 0
    onIsNeededChanged: if (!root.isNeeded) root.gone()
    // Later, because a list that is read to its end asks for the next part as soon as one has come.
    onFailedChanged: Qt.callLater(root.settle)
    onLoadingChanged: Qt.callLater(root.settle)
    onCountChanged: root.problem = ""

    TypeText {
        id: label
        objectName: "readOnText"
        x: Theme.space.md
        y: button.y
        width: Math.min(implicitWidth, root.width - 2 * Theme.space.md - button.width - Theme.space.md)
        height: button.height
        text: root.problem.length > 0 ? "This is not all of it. " + root.problem : "Loading the rest…"
        typeRole: Theme.text.body
        color: Theme.color.mutedForeground
        wrapMode: Text.Wrap
        maximumLineCount: 2
    }

    FocusButton {
        id: button
        objectName: "readOnButton"
        x: label.x + label.width + Theme.space.md
        y: Theme.space.sm
        text: "Try again"
        onActivated: {
            root.problem = "";
            for (const read of root.failed) read.more();
        }
    }
}
