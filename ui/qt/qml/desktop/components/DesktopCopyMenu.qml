import QtQuick

/** The menu of a text that has no other one, which copies `text`. It is made when it first opens. */
QtObject {
    id: root
    required property string text
    property string label: "Copy title"

    property DesktopMenu menu: null
    readonly property Component maker: Component {
        DesktopMenu {
            accessibleName: root.text
            model: [{ id: "copy", label: root.label }]
            onTriggered: DesktopClipboard.copy(root.text)
        }
    }

    /** Opens it at a point of `source`, the same item each time. */
    function openAt(source, x, y) {
        if (root.menu === null) root.menu = root.maker.createObject(source);
        root.menu.showAt(x, y);
    }
}
