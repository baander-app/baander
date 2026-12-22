import QtQuick
import Baander.Desktop.Components

/** Link from a title to the list it belongs to; it goes back to the list it was opened from as it was. */
DesktopButton {
    id: root
    property var router: null
    /** Route of the list. */
    property string path: ""

    iconName: "chevron-left"
    variant: "link"
    size: "sm"
    onClicked: {
        const from = root.router.canGoBack ? root.router.entries[root.router.historyIndex - 1] : "";
        if (from.split("?")[0] === root.path) root.router.back();
        else root.router.navigate(root.path);
    }
}
