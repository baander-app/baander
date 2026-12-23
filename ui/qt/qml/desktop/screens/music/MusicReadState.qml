import QtQuick

/** The loading, failure or empty state of a `ClientRead`, `DesktopPagedRead` or `DesktopLiveRead`; hidden once there is content. */
MusicStatePanel {
    id: root
    required property var read
    /** For a read whose answer is a single item, false. */
    property bool empty: root.read.rows.length === 0

    visible: root.state !== "ready"
    state: {
        if (root.read.loading) return "loading";
        if (root.read.errorMessage.length > 0) return "error";
        return root.empty ? "empty" : "ready";
    }
    errorMessage: root.read.errorMessage
    onRetryRequested: root.read.retry()
}
