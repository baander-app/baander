import QtQuick
import Baander.Desktop.Components

/** The files of magazines, newspapers and comics that an administrator should look at, with the corrections of their issues. */
ReviewSection {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias corrections: corrections

    read: reviewsRead
    subject: "reading"
    title: "Reading reviews"
    emptyText: "No magazine, newspaper or comic needs review."
    entries: reviewsRead.rows.map(review => ({
        // A copy can have two reasons, and its issue several copies.
        key: review.copy.publicId + ":" + review.reason,
        lines: [review.issue.publication.title, review.issue.storyLine],
        path: review.copy.path, reasonText: review.reasonText, choices: corrections.choices, review: review
    }))
    onCorrectionRequested: (id, review) => corrections.start(id, review.issue)

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "reading.review"
        parameters: ({ dates: SystemDates.words })
    }

    IssueCorrections {
        id: corrections
        client: root.client
    }
}
