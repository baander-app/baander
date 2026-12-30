import QtQuick

/** The authors or the series of the member's audiobooks, as the route says, with a search and pages. */
CoverListPage {
    id: root
    readonly property bool isAuthors: root.route.startsWith(AudiobookRoutes.authors)

    routeName: root.isAuthors ? "audiobooks.authors" : "audiobooks.series"
    title: root.isAuthors ? "Authors" : "Series"
    things: root.isAuthors ? "authors" : "series"
    keyField: "name"
    emptyDescription: root.isAuthors ? "They appear here with their audiobooks after a library scan."
        : "A book belongs to one when its files or folders name it."
    notFoundTitle: "No " + root.things + " have this name"
    delegate: AudiobookGroupCard {
        group: JSON.parse(model.json)
        isAuthor: root.isAuthors
        router: root.router
    }
}
