import QtQuick

/**
 * A `DesktopLiveRead` of a list that the server gives by `limit` and `offset`. When its last page has lost all its
 * rows, it shows the page that is the last one now.
 */
DesktopLiveRead {
    id: root
    /** The rows to ask for; `size` is what the server gives. */
    property int pageSize: 25
    /** Parameters besides the place in the list. */
    property var filter: ({})
    property int offset: 0
    readonly property int size: Number(root.meta.limit) || root.pageSize
    readonly property int total: Number(root.meta.total) || 0

    function open(offset) {
        root.offset = Math.max(0, offset);
        root.query = Object.assign({ limit: root.pageSize, offset: root.offset }, root.filter);
        root.load();
    }

    onChanged: {
        if (root.offset === 0 || root.meta.total === undefined || root.offset < root.total) return;
        Qt.callLater(root.open, Math.floor((root.total - 1) / root.size) * root.size);
    }
}
