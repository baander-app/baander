import QtQuick
import Baander.Desktop.Components

/** The files of audiobooks that do not play and the books without an author, with the corrections of the books. */
ReviewSection {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias corrections: corrections

    read: reviewsRead
    subject: "audiobook"
    title: "Audiobook reviews"
    emptyText: "No audiobook needs review."
    entries: reviewsRead.rows.map(review => ({
        key: (review.filePublicId || review.audiobook.publicId) + ":" + review.reason,
        lines: [review.audiobook.title],
        path: review.path, reasonText: review.reasonText, review: review,
        choices: corrections.choices.concat(review.lacksAuthor ? [corrections.withoutAuthor] : [])
    }))
    onCorrectionRequested: (id, review) => corrections.start(id, review.audiobook)

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "audiobooks.review"
    }

    AudiobookCorrections {
        id: corrections
        client: root.client
        offered: true
    }
}
