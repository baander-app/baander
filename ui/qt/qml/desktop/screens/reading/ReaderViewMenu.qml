import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The button "View" with its menu: how the pages stand, how large they are and on which paper, and for some titles the
 * direction that they are read in. The client core has the choices with their words. In a narrow window the menu also has what the toolbar has no room for.
 */
Item {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    /** Whether the download and full screen are in the menu. */
    property bool narrow: false
    property bool canDownload: false
    property bool downloading: false
    property bool fillsWindow: false

    readonly property alias button: button
    readonly property alias menu: menu
    readonly property var choices: root.reader.viewChoices || ({ layout: [], fit: [], paper: [] })
    readonly property var headings: root.reader.viewHeadings || ({ layout: "", fit: "", paper: "" })

    signal viewChosen(var view)
    signal directionChosen(string direction)
    signal shiftRequested()
    signal downloadRequested()
    signal fullScreenRequested()
    /** The menu is gone, and what it asked for is done. */
    signal closed()

    implicitWidth: button.width
    implicitHeight: button.height

    /** As text, because the reader reports more than the menu shows, and another model would begin the open menu anew. */
    readonly property string entries: JSON.stringify(root.group("layout")
        .concat([{ id: "shift", label: "Shift pairs", group: root.headings.layout, checked: root.reader.shifted === true, enabled: root.reader.twoPages === true }])
        .concat(root.choices.direction ? root.group("direction") : [], root.group("fit"), root.group("paper"))
        .concat(root.narrow ? [{ separator: true }] : [])
        .concat(root.narrow && root.canDownload ? [{ id: "download", label: root.downloading ? "Downloading the file…" : "Download the file", enabled: !root.downloading }] : [])
        .concat(root.narrow ? [{ id: "fullScreen", label: root.fillsWindow ? "Leave full screen" : "Full screen", shortcut: "F" }] : []))

    /** The entries of a choice below its heading. */
    function group(kind) {
        const heading = root.headings[kind];
        return [{ id: kind, label: heading, heading: true }]
            .concat(root.choices[kind].map(choice => ({
                id: kind + ":" + choice.value, label: choice.label, group: heading, checked: root.reader[kind] === choice.value
            })));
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
        // The heading over the direction is longer than those of the other menus.
        baseWidth: DesktopTheme.scaled(root.choices.direction ? 300 : 220)
        model: JSON.parse(root.entries)
        onTriggered: id => {
            const [kind, value] = id.split(":");
            if (kind === "direction") root.directionChosen(value);
            else if (value !== undefined) root.viewChosen({ [kind]: value });
            else if (kind === "shift") root.shiftRequested();
            else if (kind === "download") root.downloadRequested();
            else root.fullScreenRequested();
        }
        onClosed: Qt.callLater(root.closed)
    }
}
