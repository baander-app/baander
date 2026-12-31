import QtQuick
import Baander.Desktop.Components

/** The files of books that an administrator should look at, with the corrections of their books. */
ReviewSection {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias corrections: corrections

    read: reviewsRead
    subject: "book"
    title: "Book reviews"
    emptyText: "No book needs review."
    entries: reviewsRead.rows.map(review => ({
        // A file can have two reasons, and be the same edition as several books.
        key: [review.file.publicId, review.reason].concat(review.other ? review.other.publicId : []).join(":"),
        lines: [review.book.title, review.other ? review.other.title : ""],
        path: review.file.path, reasonText: review.reasonText, choices: root.choicesOf(review), review: review
    }))
    onCorrectionRequested: (id, review) => corrections.start(id, review.book, review.namesTwo ? review.other : null)

    /** The answers to the reason of a review stand first. */
    function choicesOf(review) {
        const [correct, join] = corrections.choices;
        if (review.namesTwo) return [{ id: "join", label: "Join both books" }, { id: "keep", label: "Keep both books" }, correct];
        return review.lacksAuthor ? [correct, { id: "author", label: "Leave without an author" }, join] : [correct, join];
    }

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "books.review"
    }

    BookCorrections {
        id: corrections
        client: root.client
    }
}
