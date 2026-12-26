import QtQuick
import Baander.Desktop.Components

/** What can be done with a playlist as a whole, for its page and its row in the overview. It is made when it first opens. */
QtObject {
    id: root
    /** The playlist as a state has it. */
    required property var playlist
    readonly property string name: String(root.playlist.name || "Playlist")
    /** A change of the playlist is on its way, and another one has to wait. */
    property bool busy: false

    signal editRequested()
    signal deleteRequested()
    signal leaveRequested()

    property DesktopMenu menu: null
    readonly property Component maker: Component {
        DesktopMenu {
            objectName: "playlistMenu"
            accessibleName: root.name
            model: root.entries()
            onTriggered: id => root.trigger(id)
        }
    }

    function entries() {
        const isOwned = root.playlist.isOwned === true;
        const entries = isOwned ? [{ id: "edit", label: "Edit playlist", enabled: !root.busy }] : [];
        entries.push({ id: "copy", label: "Copy title" });
        if (isOwned) entries.push({ separator: true }, { id: "delete", label: "Delete playlist", danger: true, enabled: !root.busy });
        else if (root.playlist.mayLeave === true) entries.push({ separator: true }, { id: "leave", label: "Leave playlist", enabled: !root.busy });
        return entries;
    }

    function trigger(id) {
        if (id === "edit") root.editRequested();
        else if (id === "copy") DesktopClipboard.copy(root.name);
        else if (id === "delete") root.deleteRequested();
        else if (id === "leave") root.leaveRequested();
    }

    /** Opens it at a point of `source`, the same item each time. */
    function openAt(source, x, y) {
        if (root.menu === null) root.menu = root.maker.createObject(source);
        root.menu.showAt(x, y);
    }

    /** Opens it below `button`, a part of `source`. */
    function openBelow(button, source) {
        const corner = button.mapToItem(source, 0, button.height + 4);
        root.openAt(source, corner.x, corner.y);
    }
}
