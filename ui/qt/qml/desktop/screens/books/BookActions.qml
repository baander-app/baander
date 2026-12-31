import QtQuick
import Baander.Desktop.Components

/** What a member does with a book: reading it, opening its page, and its marks, also from a menu. */
Item {
    id: root
    property var client: null
    property var router: null
    /** The book as the client core describes it, or null. */
    property var book: null

    readonly property alias busy: actions.busy
    readonly property alias menu: menu
    readonly property var marks: root.book && root.book.readMarks ? root.book.readMarks : []
    readonly property bool readable: root.book !== null && root.book.isReadable === true
    readonly property string favoriteText: root.book && root.book.favorite === true ? "Remove from Favorites" : "Add to Favorites"

    function read() {
        if (root.readable && root.router) root.router.navigate(BookRoutes.reader(root.book.publicId));
    }

    function open() {
        if (root.book && root.router) root.router.navigate(BookRoutes.book(root.book.publicId));
    }

    function mark(read) {
        actions.call("books.setRead", { bookId: root.book.publicId, read: read }, answer => {
            if (!answer.ok) DesktopToasts.refused(answer);
        });
    }

    function switchFavorite() {
        actions.call("favorites.set", { kind: "book", publicId: root.book.publicId, favorite: root.book.favorite !== true }, answer => {
            if (answer.ok) DesktopToasts.success(answer.value.message);
            else DesktopToasts.refused(answer);
        });
    }

    /** Opens the menu at a point of `source`. */
    function openMenu(source, x, y) {
        if (!root.book) return;
        const at = root.mapFromItem(source, x, y);
        menu.showAt(at.x, at.y);
    }

    ClientActions {
        id: actions
        client: root.client
    }

    DesktopMenu {
        id: menu
        objectName: "bookMenu"
        accessibleName: root.book ? root.book.fullName : ""
        model: (root.readable ? [{ id: "read", label: root.book.openText }] : [])
            .concat([{ id: "open", label: "About this book" }, { id: "favorite", label: root.favoriteText, enabled: !root.busy }],
                    root.marks.map(mark => ({ id: mark.read ? "markRead" : "markUnread", label: mark.label, enabled: !root.busy })))
        onTriggered: id => {
            if (id === "read") root.read();
            else if (id === "open") root.open();
            else if (id === "favorite") root.switchFavorite();
            else root.mark(id === "markRead");
        }
    }
}
