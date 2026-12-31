import QtQuick
import Baander.Desktop.Components

/** What a member does with a title, for its page and its card. It is made when it first opens. */
QtObject {
    id: root
    /** The title as the client core describes it. */
    required property var publication

    property DesktopMenu menu: null
    readonly property Component maker: Component {
        DesktopMenu {
            objectName: "publicationMenu"
            accessibleName: String(root.publication.title || "")
            model: [{ id: "favorite", label: root.publication.favorite === true ? "Remove from Favorites" : "Add to Favorites", icon: "favorites", enabled: !ReadingTitles.busy }]
                .concat(root.publication.readAll ? [{ id: "readAll", label: root.publication.readAll.label, enabled: !ReadingTitles.busy }] : [])
                .concat([{ id: "copy", label: "Copy title" }])
            onTriggered: id => {
                if (id === "favorite") ReadingTitles.setFavorite(root.publication.publicId, root.publication.favorite !== true);
                else if (id === "readAll") ReadingTitles.readAllAsked(root.publication);
                else DesktopClipboard.copy(root.publication.title);
            }
        }
    }

    /** Opens it at a point of `source`, the same item each time. */
    function openAt(source, x, y) {
        if (root.menu === null) root.menu = root.maker.createObject(source);
        root.menu.showAt(x, y);
    }
}
