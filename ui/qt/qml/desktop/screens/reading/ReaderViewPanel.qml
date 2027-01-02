import QtQuick

/**
 * How the pages of an issue stand, how large they are and on which paper, and for some titles the direction that they are read
 * in. The client core has the choices with their words.
 */
ViewPanel {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    readonly property var viewChoices: root.reader.viewChoices || ({})
    readonly property var headings: root.reader.viewHeadings || ({})

    readonly property alias layoutOptions: layoutOptions
    readonly property alias shiftSwitch: shiftSwitch
    readonly property alias textSwitch: textSwitch
    readonly property alias textSizeSteps: textSizeSteps
    readonly property alias directionOptions: directionOptions
    readonly property alias fitOptions: fitOptions
    readonly property alias paperOptions: paperOptions

    signal viewChosen(var view)
    signal directionChosen(string direction)
    signal shiftRequested()
    /** The words of the pages take the place of the pages, or give it back. */
    signal textRequested(bool on)
    signal textSizeChosen(int size)

    ViewOptions {
        id: layoutOptions
        width: parent.width
        spacing: root.rowSpacing
        heading: root.headings.layout || ""
        choices: root.viewChoices.layout || []
        value: root.reader.layout
        onChosen: value => root.viewChosen({ layout: value })
    }

    ViewSwitch {
        id: shiftSwitch
        width: parent.width
        visible: root.reader.twoPages === true
        text: "Move pairs by one page"
        on: root.reader.shifted === true
        onSwitched: root.shiftRequested()
    }

    ViewSwitch {
        id: textSwitch
        width: parent.width
        visible: root.reader.offersText === true
        text: "Read as text"
        on: !!root.reader.text
        onSwitched: on => root.textRequested(on)
    }

    ViewSteps {
        id: textSizeSteps
        readonly property var text: root.reader.text || null
        width: parent.width
        spacing: root.rowSpacing
        visible: textSizeSteps.text !== null
        heading: textSizeSteps.text !== null ? textSizeSteps.text.sizeHeading : ""
        steps: textSizeSteps.text !== null ? textSizeSteps.text.sizeSteps : []
        onPressed: index => root.textSizeChosen(textSizeSteps.steps[index].size)
    }

    ViewOptions {
        id: directionOptions
        width: parent.width
        spacing: root.rowSpacing
        visible: !!root.viewChoices.direction
        heading: root.headings.direction || ""
        choices: root.viewChoices.direction || []
        value: root.reader.direction
        onChosen: value => root.directionChosen(value)
    }

    ViewOptions {
        id: fitOptions
        width: parent.width
        spacing: root.rowSpacing
        visible: !!root.viewChoices.fit
        heading: root.headings.fit || ""
        choices: root.viewChoices.fit || []
        value: root.reader.zoomText ? null : root.reader.fit
        onChosen: value => root.viewChosen({ fit: value })
    }

    ViewOptions {
        id: paperOptions
        width: parent.width
        spacing: root.rowSpacing
        heading: root.headings.paper || ""
        choices: root.viewChoices.paper || []
        value: root.reader.paper
        swatches: PagePaper.whites
        onChosen: value => root.viewChosen({ paper: value })
    }
}
