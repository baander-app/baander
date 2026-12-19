import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Watched/unwatched action menu for a movie, episode, season or series. Calls the shared
 * activity watched endpoint and reports the resulting state through `finished`.
 */
Item {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string kind: "movie"
    property string publicId: ""
    property bool busy: false
    property string errorMessage: ""

    readonly property alias button: menuButton
    readonly property alias menu: menuPopup

    signal finished(bool ok, bool watched, string error)

    implicitWidth: menuButton.width
    implicitHeight: menuButton.height

    function mark(watched) {
        if (root.busy) return;
        if (!root.api || typeof root.api.put !== "function" || root.publicId.length === 0) {
            root.errorMessage = "The watched action is unavailable.";
            root.finished(false, watched, root.errorMessage);
            return;
        }
        root.busy = true;
        root.errorMessage = "";
        const targetKind = root.kind;
        const targetId = root.publicId;
        root.api.put("/api/activity/watched/" + encodeURIComponent(targetKind) + "/" + encodeURIComponent(targetId),
                     { watched: watched }, function(response) {
            root.busy = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Could not update the watched state. Try again.";
                root.finished(false, watched, root.errorMessage);
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            const effective = data && data.watched !== undefined ? data.watched === true : watched;
            root.finished(true, effective, "");
        });
    }

    function markWatched() { root.mark(true); }
    function markUnwatched() { root.mark(false); }

    DesktopIconButton {
        id: menuButton
        objectName: "watchedMenuButton"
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
        model: [
            { id: "watched", label: "Mark as watched", icon: "check" },
            { id: "unwatched", label: "Mark as unwatched", icon: "close" }
        ]
        onTriggered: function(id) {
            if (id === "watched") root.markWatched();
            else root.markUnwatched();
        }
    }
}
