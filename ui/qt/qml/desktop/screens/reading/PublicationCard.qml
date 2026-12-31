import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A title with its newest issue, which a click on the cover previews. The name opens its issues, or the only one. A
 * favorite has a star on its cover.
 */
ReadingCard {
    id: root
    property var router: null
    property var publication: ({})

    readonly property bool favorite: root.publication.favorite === true
    readonly property alias favoriteSign: favoriteSign
    readonly property alias titleMenu: titleMenu

    issue: root.publication.latestIssue || null
    name: String(root.publication.title || "")
    lines: [root.publication.newestLine, root.publication.unreadText]
    isRead: root.publication.isRead === true
    positionKey: "title:" + root.publication.publicId
    Accessible.name: [root.name].concat(root.shownLines, root.doneText, root.favorite ? "Favorite" : "").filter(part => part).join(", ")

    onOpened: {
        if (root.router) root.router.navigate(ReadingRoutes.title(root.publication));
    }
    onMenuRequested: (x, y) => titleMenu.openAt(root, x, y)

    PublicationMenu {
        id: titleMenu
        publication: root.publication
    }

    // At the lower edge, because a masthead takes the whole width of the upper one.
    Rectangle {
        id: favoriteSign
        x: root.cover.width - width - 8
        y: root.cover.height - height - 8
        visible: root.favorite
        width: 24
        height: 24
        radius: 12
        color: DesktopTheme.color.card

        DesktopIcon {
            anchors.centerIn: parent
            name: "favorites"
            size: 14
            filled: true
            tone: "accent"
        }
    }
}
