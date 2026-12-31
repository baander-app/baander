import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The button "View" of a reader with its menu, whose choices the reader gives. In a narrow window the menu also has what the
 * toolbar has no room for.
 */
Item {
    id: root
    /** The choices, as entries of a `DesktopMenu`. */
    property var choices: []
    /** Whether the download and full screen are in the menu. */
    property bool narrow: false
    property bool canDownload: false
    property bool downloading: false
    property bool fillsWindow: false
    property real menuWidth: DesktopTheme.scaled(220)

    readonly property alias button: button
    readonly property alias menu: menu

    signal chosen(string id)
    signal downloadRequested()
    signal fullScreenRequested()
    /** The menu is gone, and what it asked for is done. */
    signal closed()

    implicitWidth: button.width
    implicitHeight: button.height

    /** As text, because the reader reports more than the menu shows, and another model would begin the open menu anew. */
    readonly property string entries: JSON.stringify(root.choices
        .concat(root.narrow ? [{ separator: true }] : [])
        .concat(root.narrow && root.canDownload ? [{ id: "download", label: root.downloading ? "Downloading the file…" : "Download the file", enabled: !root.downloading }] : [])
        .concat(root.narrow ? [{ id: "fullScreen", label: root.fillsWindow ? "Leave full screen" : "Full screen", shortcut: "F" }] : []))

    /** The entries of a choice below its heading. */
    function group(kind, heading, choices, value) {
        return [{ id: kind, label: heading, heading: true }]
            .concat(choices.map(choice => ({ id: kind + ":" + choice.value, label: choice.label, group: heading, checked: value === choice.value })));
    }

    DesktopIconButton {
        id: button
        objectName: "readerView"
        iconName: "settings2"
        tooltip: "View"
        variant: "ghost"
        onClicked: {
            if (menu.opened) menu.close();
            else menu.showAt(button.width - menu.baseWidth, button.height + 8);
        }
    }

    DesktopMenu {
        id: menu
        objectName: "readerViewMenu"
        accessibleName: "View"
        baseWidth: root.menuWidth
        model: JSON.parse(root.entries)
        onTriggered: id => {
            if (id === "download") root.downloadRequested();
            else if (id === "fullScreen") root.fullScreenRequested();
            else root.chosen(id);
        }
        onClosed: Qt.callLater(root.closed)
    }
}
