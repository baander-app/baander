import QtQuick

/**
 * A card with the first page of an issue. Mastheads run to the edge of the page, so the cell shows all of it instead of
 * cutting it.
 */
PreviewCard {
    id: root
    /** The issue on the cover, or null for a title that has none. */
    property var issue: null
    property bool isRead: false

    kind: "issue"
    itemId: root.issue ? String(root.issue.publicId) : ""
    coverSource: root.issue && root.issue.coverUrl ? String(root.issue.coverUrl) : ""
    coverIcon: "ebooks"
    doneText: root.isRead ? "Read" : ""
}
