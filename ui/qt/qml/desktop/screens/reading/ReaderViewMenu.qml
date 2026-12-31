import QtQuick
import Baander.DesktopTheme

/**
 * How the pages of an issue stand, how large they are and on which paper, and for some titles the direction that they are read
 * in. The client core has the choices with their words.
 */
ViewMenu {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    readonly property var viewChoices: root.reader.viewChoices || ({ layout: [], fit: [], paper: [] })
    readonly property var headings: root.reader.viewHeadings || ({ layout: "", fit: "", paper: "" })

    signal viewChosen(var view)
    signal directionChosen(string direction)
    signal shiftRequested()

    // The heading over the direction is longer than those of the other menus.
    menuWidth: DesktopTheme.scaled(root.viewChoices.direction ? 300 : 220)
    choices: root.choicesOf("layout")
        .concat([{ id: "shift", label: "Shift pairs", group: root.headings.layout, checked: root.reader.shifted === true, enabled: root.reader.twoPages === true }])
        .concat(root.viewChoices.direction ? root.choicesOf("direction") : [], root.choicesOf("fit"), root.choicesOf("paper"))
    onChosen: id => {
        const [kind, value] = id.split(":");
        if (kind === "shift") root.shiftRequested();
        else if (kind === "direction") root.directionChosen(value);
        else root.viewChosen({ [kind]: value });
    }

    function choicesOf(kind) { return root.group(kind, root.headings[kind], root.viewChoices[kind], root.reader[kind]); }
}
