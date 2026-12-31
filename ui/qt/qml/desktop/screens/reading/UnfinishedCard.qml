import QtQuick

/** An issue or a book under Continue Reading, where a press goes on reading. */
PreviewCard {
    id: root
    property var client: null
    property var router: null
    /** `{ issue }` or `{ book }`, as the client core describes them. */
    property var entry: ({})
    readonly property var issue: root.entry.issue || null
    readonly property var book: root.entry.book || null
    readonly property var item: root.issue || root.book || ({})
    readonly property Item actions: root.issue ? issueActions : bookActions

    itemId: String(root.item.publicId || "")
    coverSource: String(root.item.coverUrl || "")
    coverIcon: "ebooks"
    name: String((root.issue ? root.issue.publication.title : root.item.title) || "")
    lines: [root.issue ? root.issue.issueLine : root.item.authorsText, root.item.progressText]
    actText: String(root.item.openText || "")
    positionKey: "continue:" + root.itemId
    onOpened: root.goOn()
    onActed: root.goOn()
    onMenuRequested: (x, y) => root.actions.openMenu(root, x, y)

    function goOn() { root.issue ? issueActions.open() : bookActions.read(); }

    IssueActions {
        id: issueActions
        client: root.client
        router: root.router
        issue: root.issue
    }

    BookActions {
        id: bookActions
        client: root.client
        router: root.router
        book: root.book
    }
}
