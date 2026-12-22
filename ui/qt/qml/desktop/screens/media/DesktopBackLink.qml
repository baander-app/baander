import QtQuick

/** Link from a title to the list it belongs to; it goes back to the list it was opened from as it was. */
DesktopTextLink {
    id: root
    property var router: null
    /** Route of the list. */
    property string path: ""

    /**
     * History index of the list at `path` the title was opened from, or -1 when it was opened from
     * elsewhere. Pages of the title itself and of the list's other titles may lie between the two.
     */
    function openedFrom(path) {
        if (!root.router || !root.router.entries) return -1;
        for (let i = root.router.historyIndex - 1; i >= 0; --i) {
            const from = root.router.entries[i].split("?")[0];
            if (from === path) return i;
            if (from !== root.router.path && !from.startsWith(path + "/")) return -1;
        }
        return -1;
    }

    iconName: "chevron-left"
    onClicked: {
        const list = root.openedFrom(root.path);
        if (list >= 0) root.router.back(root.router.historyIndex - list);
        else root.router.navigate(root.path);
    }
}
