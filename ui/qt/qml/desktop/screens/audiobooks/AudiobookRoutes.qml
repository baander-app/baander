pragma Singleton
import QtQuick

/** The routes of audiobooks. Authors and series are known by their names. */
QtObject {
    id: root
    readonly property string home: "/audiobooks"
    readonly property string books: "/audiobooks/books"
    readonly property string authors: "/audiobooks/authors"
    readonly property string series: "/audiobooks/series"

    function book(bookId) { return root.books + "/" + encodeURIComponent(bookId); }
    function author(name) { return root.authors + "/" + encodeURIComponent(name); }
    function seriesNamed(name) { return root.series + "/" + encodeURIComponent(name); }
    function booksNamed(words) { return root.books + "?q=" + encodeURIComponent(words); }
}
