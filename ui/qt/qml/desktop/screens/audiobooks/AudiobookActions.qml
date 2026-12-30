import QtQuick

/** What a member does with a book, and the corrections that an administrator makes. */
ListeningActions {
    id: root
    /** The book as the client core describes it, or null. */
    property var book: null
    /** The `AudiobookCorrections` of the page, or null where the menu offers none. */
    property var corrections: null

    item: root.book
    markName: "audiobooks.setFinished"
    markId: "audiobookId"
    path: root.book ? AudiobookRoutes.book(root.book.publicId) : ""
    choices: root.corrections && root.corrections.offered ? root.corrections.choices : []
    onCorrectionRequested: id => root.corrections.start(id, root.book)
}
