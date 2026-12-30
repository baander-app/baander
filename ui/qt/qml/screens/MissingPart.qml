import QtQuick

/**
 * Whether a part of some lists is missing because it could not be read, and what a page says of it. The client core reads
 * on by itself once the server answers.
 */
QtObject {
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
    readonly property string text: !root.isNeeded ? "" : root.problem.length > 0 ? "This is not all of it. " + root.problem : "Loading the rest…"

    /** Asks for what is missing. */
    function readOn() {
        root.problem = "";
        for (const read of root.failed) read.more();
    }

    function settle() {
        if (root.failed.length > 0) {
            root.problem = root.failed[0].moreError;
            root.isNeeded = true;
        } else if (!root.loading) {
            root.isNeeded = false;
        }
    }

    // Later, because a list that is read to its end asks for the next part as soon as one has come.
    onFailedChanged: Qt.callLater(root.settle)
    onLoadingChanged: Qt.callLater(root.settle)
    onCountChanged: root.problem = ""
}
