import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Marks an episode, a season or a series as watched or unwatched, and copies its `title` where the owner names one.
 * `changed` follows a saved change.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string kind: "movie"
    property string publicId: ""
    property string title: ""
    property bool showButton: true

    readonly property alias button: menuButton
    readonly property alias menu: menuPopup
    readonly property alias busy: actions.busy

    signal changed()

    implicitWidth: root.showButton ? menuButton.implicitWidth : 0
    implicitHeight: root.showButton ? menuButton.implicitHeight : 0

    function openAt(source, x, y) {
        if (root.publicId.length === 0 && root.title.length === 0) return;
        const mapped = source && typeof root.mapFromItem === "function"
            ? root.mapFromItem(source, x, y) : ({ x: x, y: y });
        if (menuPopup.opened) menuPopup.close();
        menuPopup.showAt(mapped.x, mapped.y);
        root.forceActiveFocus();
    }

    function mark(watched) {
        if (root.busy || root.publicId.length === 0) return;
        actions.call("viewing.setWatched", { kind: root.kind, publicId: root.publicId, watched: watched }, answer => {
            if (answer.ok) root.changed();
            else DesktopToasts.refused(answer);
        });
    }

    function markWatched() { root.mark(true); }
    function markUnwatched() { root.mark(false); }

    ClientActions {
        id: actions
        client: root.client
    }

    DesktopIconButton {
        id: menuButton
        objectName: "watchedMenuButton"
        visible: root.showButton
        iconName: "more"
        tooltip: "Watched options"
        size: "iconSm"
        variant: "ghost"
        enabled: !root.busy && root.publicId.length > 0
        onClicked: {
            if (menuPopup.opened) menuPopup.close();
            else menuPopup.showAt(0, menuButton.height + 4);
        }
    }

    DesktopMenu {
        id: menuPopup
        objectName: "watchedMenu"
        accessibleName: "Watched options"
        model: [
            { id: "watched", label: "Mark as watched", icon: "check", enabled: root.publicId.length > 0 },
            { id: "unwatched", label: "Mark as unwatched", icon: "close", enabled: root.publicId.length > 0 }
        ].concat(root.title.length > 0 ? [{ id: "copyTitle", label: "Copy title" }] : [])
        onTriggered: function(id) {
            if (id === "copyTitle") DesktopClipboard.copy(root.title);
            else if (id === "watched") root.markWatched();
            else root.markUnwatched();
        }
    }
}
