import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A show among others. A click on the cover previews it, and its name opens it. */
PreviewCard {
    id: root
    property var router: null
    property var corrections: null
    property var show: ({})

    readonly property alias menu: menu

    kind: "podcastShow"
    itemId: String(root.show.publicId || "")
    coverSource: String(root.show.coverUrl || "")
    coverIcon: "podcasts"
    coverColor: DesktopTheme.color.muted
    coverRatio: 1
    name: String(root.show.title || "")
    lines: [root.show.author, root.show.episodesText]
    positionKey: "show:" + root.itemId

    onOpened: root.router.navigate(PodcastRoutes.show(root.itemId))
    onMenuRequested: (x, y) => menu.showAt(x, y)

    DesktopMenu {
        id: menu
        objectName: "podcastShowMenu"
        accessibleName: root.name
        model: [{ id: "open", label: "Open" }]
            .concat(root.corrections && root.corrections.offered ? [{ separator: true }].concat(root.corrections.showChoices) : [])
        onTriggered: id => {
            if (id === "open") root.opened();
            else root.corrections.start(id, root.show);
        }
    }
}
