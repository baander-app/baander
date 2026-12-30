import QtQuick
import Baander.Desktop.Components

/** What a member does with a bookmark or a highlight of a list. */
Item {
    id: root
    /** The mark that the menu was opened for. */
    property var mark: ({})
    readonly property alias menu: menu

    signal opened(var mark)

    /** Opens the menu of `mark` at a point of `source`. */
    function show(mark, source, x, y) {
        root.mark = mark;
        const at = root.mapFromItem(source, x, y);
        menu.showAt(at.x, at.y);
    }

    DesktopMenu {
        id: menu
        objectName: "markMenu"
        accessibleName: root.mark.title || ""
        model: [
            { id: "open", label: "Open the page" },
            { id: "note", label: root.mark.note ? "Edit the note" : "Add a note" },
            { id: "remove", label: root.mark.kind === "highlight" ? "Remove the highlight" : "Remove the bookmark", icon: "trash", danger: true }
        ]
        onTriggered: id => {
            if (id === "open") root.opened(root.mark);
            else if (id === "note") PageMarks.noteRequested(root.mark);
            else PageMarks.remove(root.mark);
        }
    }
}
