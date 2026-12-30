import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What a feed or a file says of a show or an episode: text, in which web addresses are links. It comes from outside, so
 * every piece is escaped before the links add markup. The keyboard and a right click reach the links in a menu.
 */
FocusScope {
    id: root
    /** `{ text, address }` of each part, as the client core gives them. */
    property var parts: []
    property QtObject typeRole: DesktopTheme.text.bodySm
    /** Opens an address outside the app; false when nothing does. */
    property var opener: address => Qt.openUrlExternally(address)

    readonly property var addresses: root.parts.filter(part => part.address).map(part => part.address)
    readonly property alias label: label
    readonly property alias menu: menu

    implicitHeight: label.implicitHeight
    activeFocusOnTab: root.addresses.length > 0

    Accessible.role: Accessible.StaticText
    Accessible.name: root.parts.map(part => part.text).join("")
    Accessible.description: root.addresses.length > 0 ? "Return opens a list of the links" : ""
    Accessible.onPressAction: root.openMenu(0, 0)

    function escaped(text) {
        return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/\r?\n/g, "<br>");
    }

    /** The links are its only markup. Each has the number of its address, because Qt hands on an address as it was escaped. */
    function markup() {
        let links = 0;
        return root.parts.map(part => part.address ? '<a href="' + links++ + '">' + root.escaped(part.text) + "</a>" : root.escaped(part.text)).join("");
    }

    function open(address) {
        if (!root.opener(address)) DesktopToasts.error("Could not open " + address + ".");
    }

    function openMenu(x, y) { menu.showAt(x, y); }

    Keys.onPressed: event => {
        if (!DesktopKeys.presses(event) && !DesktopKeys.opensMenu(event)) return;
        root.openMenu(0, 0);
        event.accepted = true;
    }

    DesktopText {
        id: label
        // Longer lines are hard to read.
        width: Math.min(root.width, DesktopTheme.scaled(704))
        textFormat: Text.StyledText
        text: root.markup()
        typeRole: root.typeRole
        linkColor: DesktopTheme.color.accentText
        fit: "wrap"
        Accessible.ignored: true
        onLinkActivated: link => root.open(root.addresses[Number(link)])

        HoverHandler {
            enabled: label.hoveredLink.length > 0
            cursorShape: Qt.PointingHandCursor
        }
    }

    TapHandler {
        acceptedButtons: Qt.RightButton
        gesturePolicy: TapHandler.WithinBounds
        onTapped: point => root.openMenu(point.position.x, point.position.y)
    }

    DesktopFocusRing {}

    DesktopMenu {
        id: menu
        objectName: "podcastNotesMenu"
        accessibleName: "Notes"
        baseWidth: DesktopTheme.scaled(360)
        model: root.addresses.map((address, index) => ({ id: "link-" + index, label: address }))
            .concat(root.addresses.length > 0 ? [{ separator: true }] : [], [{ id: "copy", label: "Copy text" }])
        onTriggered: id => {
            if (id === "copy") DesktopClipboard.copy(root.Accessible.name);
            else root.open(root.addresses[Number(id.slice(5))]);
        }
    }
}
