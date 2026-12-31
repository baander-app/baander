import QtQuick

/** The authors or the series of the member's books, as the route says, with a search and pages. */
CoverListPage {
    id: root
    readonly property bool isAuthors: root.route.startsWith(BookRoutes.authors)

    routeName: root.isAuthors ? "books.authors" : "books.series"
    title: root.isAuthors ? "Authors of books" : "Series of books"
    things: root.isAuthors ? "authors" : "series"
    keyField: "name"
    emptyDescription: root.isAuthors ? "They appear here with their books after a library scan." : "A book belongs to one when its file names it."
    notFoundTitle: "No " + root.things + " have this name"

    delegate: BookGroupCard {
        group: JSON.parse(model.json)
        isAuthor: root.isAuthors
        router: root.router
    }
}
