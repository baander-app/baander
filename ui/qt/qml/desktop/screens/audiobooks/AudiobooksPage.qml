import QtQuick

/** Every book of the member's libraries, with a search, an order and pages. */
CoverListPage {
    id: root
    routeName: "audiobooks.books"
    title: "All audiobooks"
    things: "audiobooks"
    orders: [
        { value: "title_asc", label: "Title" },
        { value: "author_asc", label: "Author" },
        { value: "added_desc", label: "Recently added" }
    ]
    emptyDescription: "They appear here after a library scan."
    notFoundTitle: "No audiobook found"
    notFoundDescription: "No audiobook has these words in its title, its series or the names of its authors and narrators."
    delegate: AudiobookCard {
        book: JSON.parse(model.json)
        client: root.client
        controller: root.controller
        router: root.router
        corrections: bookCorrections
    }

    AudiobookCorrections {
        id: bookCorrections
        client: root.client
        auth: root.auth
    }
}
