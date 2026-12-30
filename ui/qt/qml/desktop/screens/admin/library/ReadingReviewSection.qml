import QtQuick
import Baander.Desktop.Components

/** The files of magazines and newspapers that an administrator should look at, with the corrections of their issues. */
ReviewSection {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias corrections: corrections

    read: reviewsRead
    subject: "reading"
    title: "Reading reviews"
    emptyText: "No magazine or newspaper needs review."
    entries: reviewsRead.rows.map(review => ({
        // A copy can have two reasons, and its issue several copies.
        key: review.copy.publicId + ":" + review.reason,
        lines: [review.issue.publication.title, review.issue.issueLine],
        path: review.copy.path, reasonText: review.reasonText, choices: corrections.choices, review: review
    }))
    onCorrectionRequested: (id, review) => corrections.start(id, review.issue)

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "reading.review"
        parameters: ({ dates: ReadingDates.words })
    }

    IssueCorrections {
        id: corrections
        client: root.client
    }
}
