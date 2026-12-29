import QtQuick
import Baander.Desktop.Components

/** A title with its newest issue, which a click on the cover previews. The name opens its issues, or the only one. */
ReadingCard {
    id: root
    property var router: null
    property var publication: ({})

    issue: root.publication.latestIssue || null
    name: String(root.publication.title || "")
    lines: [root.publication.newestLine, root.publication.unreadText]
    isRead: root.publication.isRead === true
    positionKey: "title:" + root.publication.publicId

    onOpened: {
        if (!root.router) return;
        const only = root.publication.opensIssueId;
        root.router.navigate(only.length > 0 ? "/reading/issues/" + encodeURIComponent(only)
            : "/reading/publications/" + encodeURIComponent(root.publication.publicId));
    }
    onMenuRequested: (x, y) => copyMenu.openAt(root, x, y)

    DesktopCopyMenu {
        id: copyMenu
        text: root.name
    }
}
