import Baander.Components

/** What stands in the place of a page while the `read` that it shows is on its way, has failed, or has nothing. */
ListState {
    id: root
    /** A ClientRead. */
    required property var read
    /** The answer is there and has nothing to show. */
    property bool isEmpty: false
    property string emptyHeading: ""
    property string emptyMessage: ""

    readonly property bool failed: root.read.errorMessage.length > 0

    readonly property bool isNeeded: root.read.loading || root.failed || root.isEmpty

    visible: root.isNeeded
    state: root.read.loading ? "loading" : root.failed ? "rowError" : "emptyHome"
    heading: root.state === "emptyHome" ? root.emptyHeading : ""
    message: root.state === "emptyHome" ? root.emptyMessage : root.read.errorMessage
    onRetryRequested: root.read.retry()
    // The button that there is now gets the focus that waited here.
    onStateChanged: if (root.isNeeded && root.activeFocus) Qt.callLater(root.focusInitial)
}
