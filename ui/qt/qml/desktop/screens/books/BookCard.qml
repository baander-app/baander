import QtQuick

/** A book among others, or under Continue reading, where a press goes on reading. */
PreviewCard {
    id: root
    property var client: null
    property var router: null
    property var book: ({})
    /** Whether the member has begun the book and a press goes on with it. */
    property bool continues: false
    /** What stands below the title: `authors`, or on the page of a series or an author where the book belongs, as `number` or `series`. */
    property string shows: "authors"
    readonly property alias actions: actions

    kind: "book"
    itemId: String(root.book.publicId || "")
    coverSource: String(root.book.coverUrl || "")
    coverIcon: "ebooks"
    name: String(root.book.title || "")
    lines: [{ authors: root.book.authorsText, number: root.book.numberText, series: root.book.seriesText }[root.shows], root.book.problemText, root.book.progressText]
    doneText: root.book.isRead && !root.book.isBegun ? "Read" : ""
    actText: root.continues ? String(root.book.openText || "") : ""
    positionKey: (root.continues ? "continue:" : "book:") + root.itemId
    onOpened: root.continues ? actions.read() : actions.open()
    onActed: actions.read()
    onMenuRequested: (x, y) => actions.openMenu(root, x, y)

    BookActions {
        id: actions
        client: root.client
        router: root.router
        book: root.book
    }
}
