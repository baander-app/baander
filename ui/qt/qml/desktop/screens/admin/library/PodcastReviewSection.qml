import QtQuick
import Baander.Desktop.Components

/** The episodes that do not play and those with an uncertain date, which a correction can settle. */
ReviewSection {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias corrections: corrections

    read: reviewsRead
    subject: "podcast"
    title: "Podcast reviews"
    emptyText: "No podcast episode needs review."
    entries: reviewsRead.rows.map(review => ({
        key: review.episode.publicId + ":" + review.reason,
        lines: [review.episode.title, review.episode.show.title],
        path: review.episode.path, reasonText: review.reasonText, review: review,
        choices: review.isCorrectable ? corrections.episodeChoices : []
    }))
    onCorrectionRequested: (id, review) => corrections.start(id, review.episode)

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "podcasts.review"
        parameters: ({ dates: SystemDates.words })
    }

    PodcastCorrections {
        id: corrections
        client: root.client
        offered: true
    }
}
