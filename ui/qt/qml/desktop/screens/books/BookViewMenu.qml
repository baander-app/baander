import QtQuick

/** How the pages of a book stand, how its text looks and on which paper. The client core has the choices with their words. */
ViewMenu {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    readonly property var view: root.reader.view || ({})
    readonly property var headings: root.reader.viewHeadings || ({})

    signal viewChosen(var view)

    choices: root.choicesOf("pages").concat(root.reader.fixed === true ? [] : root.textChoices(), root.choicesOf("paper"))
    onChosen: id => {
        const [kind, value] = id.split(":");
        root.viewChosen({ [kind]: kind === "size" ? Number(value) : kind === "simple" ? root.view.simple !== true : value });
    }

    function choicesOf(kind) { return root.group(kind, root.headings[kind] || "", root.reader.viewChoices?.[kind] || [], root.view[kind]); }

    function textChoices() {
        return [{ id: "size", label: root.headings.size || "", heading: true }]
            .concat((root.reader.sizeSteps || []).map(step => ({
                // Two steps can lead to the same size.
                id: "size:" + step.size + ":" + step.label, label: step.label, group: root.headings.size, enabled: step.possible === true, stays: true
            })))
            .concat(root.choicesOf("margins"), root.choicesOf("lines"),
                    [{ id: "simple", label: root.headings.simple || "", checked: root.view.simple === true }]);
    }
}
