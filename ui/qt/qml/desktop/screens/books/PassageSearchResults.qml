import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The books that have the searched words, each with its best passages. A passage opens in the reader. */
FoundInFiles {
    id: root
    property var client: null
    readonly property alias pager: pager

    entries: root.answered ? root.read.rows.map(row => ({
        publicId: row.book.publicId, name: row.book.fullName, title: row.book.title, line: row.book.authorsText, coverUrl: row.book.coverUrl,
        allText: row.allText || "", finds: row.finds
    })) : []
    loadingText: "Searching the books…"
    findKey: "key"
    // The name of a chapter is longer than the number of a page.
    stacked: true
    onTitleOpened: entry => root.router.navigate(BookRoutes.book(entry.publicId))
    onFindOpened: (entry, find) => root.router.navigate(BookRoutes.readerAt(entry.publicId, find.place, root.words))
    onAllRequested: entry => root.router.navigate(BookRoutes.readerAt(entry.publicId, entry.finds[0].place, root.words, true))

    MediaPager {
        id: pager
        anchors.horizontalCenter: parent.horizontalCenter
        read: root.read
        label: "Pages of found books"
        onPageRequested: page => root.read.page = page
    }
}
