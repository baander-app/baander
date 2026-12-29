import QtQuick
import Baander.Desktop.Components

/** What a member does with an issue: opening it and marking it as read or unread, also from a menu. */
Item {
    id: root
    property var client: null
    property var router: null
    /** The issue as the client core describes it, or null. */
    property var issue: null

    readonly property alias busy: actions.busy
    readonly property alias menu: menu
    readonly property var marks: root.issue && root.issue.readMarks ? root.issue.readMarks : []

    function open() {
        if (root.issue && root.router) root.router.navigate("/reading/issues/" + encodeURIComponent(root.issue.publicId));
    }

    function mark(read) {
        actions.call("reading.setRead", { issueId: root.issue.publicId, read: read }, answer => {
            if (!answer.ok) DesktopToasts.refused(answer);
        });
    }

    /** Opens the menu at a point of `source`. */
    function openMenu(source, x, y) {
        if (!root.issue) return;
        const at = root.mapFromItem(source, x, y);
        menu.showAt(at.x, at.y);
    }

    ClientActions {
        id: actions
        client: root.client
    }

    DesktopMenu {
        id: menu
        objectName: "issueMenu"
        accessibleName: root.issue ? root.issue.fullName : ""
        model: [{ id: "open", label: root.issue ? root.issue.openText : "" }]
            .concat(root.marks.map(mark => ({ id: mark.read ? "read" : "unread", label: mark.label, enabled: !root.busy })))
        onTriggered: id => {
            if (id === "open") root.open();
            else root.mark(id === "read");
        }
    }
}
