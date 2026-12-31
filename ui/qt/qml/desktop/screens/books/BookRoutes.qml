pragma Singleton
import QtQuick

/** The routes of books. Authors and series are known by their names. */
QtObject {
    id: root
    readonly property string home: "/reading/books"
    readonly property string authors: "/reading/books/authors"
    readonly property string series: "/reading/books/series"

    function book(bookId) { return root.home + "/" + encodeURIComponent(bookId); }
    /** The open book, where the member stopped. */
    function reader(bookId) { return root.book(bookId) + "/read"; }
    /** The open book at this place, with the searched words marked in it and, with `listsFinds`, all finds beside the pages. */
    function readerAt(bookId, place, words, listsFinds) {
        const parts = (place ? ["section=" + place.section, "character=" + place.character] : [])
            .concat(listsFinds ? ["list=finds"] : [], words ? ["q=" + encodeURIComponent(words)] : []);
        return root.reader(bookId) + (parts.length > 0 ? "?" + parts.join("&") : "");
    }
    function author(name) { return root.authors + "/" + encodeURIComponent(name); }
    function seriesNamed(name) { return root.series + "/" + encodeURIComponent(name); }
    function booksNamed(words) { return root.home + "?q=" + encodeURIComponent(words); }
}
