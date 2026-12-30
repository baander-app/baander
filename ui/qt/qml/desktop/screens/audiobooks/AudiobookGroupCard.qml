import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An author or a series with the cover of its first book. A press opens its books. */
PreviewCard {
    id: root
    property var router: null
    property var group: ({})
    /** The group is an author, and otherwise a series. */
    property bool isAuthor: false

    coverSource: String(root.group.coverUrl || "")
    coverIcon: "audiobook"
    coverColor: DesktopTheme.color.muted
    coverRatio: 1
    name: String(root.group.name || "")
    lines: [root.group.authorsText, root.group.booksText]
    acts: true
    positionKey: (root.isAuthor ? "author:" : "series:") + root.name

    onOpened: root.open()
    onActed: root.open()
    onMenuRequested: (x, y) => copyMenu.openAt(root, x, y)

    function open() { root.router.navigate(root.isAuthor ? AudiobookRoutes.author(root.name) : AudiobookRoutes.seriesNamed(root.name)); }

    DesktopCopyMenu {
        id: copyMenu
        text: root.name
    }
}
