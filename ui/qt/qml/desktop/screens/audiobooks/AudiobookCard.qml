import QtQuick
import Baander.DesktopTheme

/** A book among others, or under Continue Listening, where a click on the cover goes on listening. */
PreviewCard {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var corrections: null
    property var book: ({})
    /** Whether the member has begun the book and a press goes on with it. */
    property bool continues: false
    /** What stands below the title: `authors`, or on the page of a series or an author where the book belongs, as `place` or `series`. */
    property string shows: "authors"

    readonly property alias actions: actions

    kind: "audiobook"
    itemId: String(root.book.publicId || "")
    coverSource: String(root.book.coverUrl || "")
    coverIcon: "audiobook"
    coverColor: DesktopTheme.color.muted
    coverRatio: 1
    name: String(root.book.title || "")
    lines: [{ authors: root.book.authorsText, place: root.book.placeText, series: root.book.seriesText }[root.shows],
        root.book.isFinished ? "" : root.book.progressText]
    doneText: root.book.isFinished ? root.book.progressText : ""
    actText: root.continues ? actions.playText : ""
    positionKey: (root.continues ? "continue:" : "book:") + root.itemId

    onOpened: actions.open()
    onActed: actions.play()
    onMenuRequested: (x, y) => actions.openMenu(root, x, y)

    AudiobookActions {
        id: actions
        client: root.client
        controller: root.controller
        router: root.router
        book: root.book
        corrections: root.corrections
    }
}
