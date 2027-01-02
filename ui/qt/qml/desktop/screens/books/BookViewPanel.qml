import QtQuick
import Baander.Desktop.Components

/** How the pages of a book stand, how its text looks and on which paper. The client core has the choices with their words. */
ViewPanel {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    readonly property var view: root.reader.view || ({})
    readonly property var viewChoices: root.reader.viewChoices || ({})
    readonly property var headings: root.reader.viewHeadings || ({})
    /** The publisher laid out every page, which leaves nothing to choose about the text. */
    readonly property bool fixed: root.reader.fixed === true

    readonly property alias pagesOptions: pagesOptions
    readonly property alias sizeSteps: sizeSteps
    readonly property alias marginOptions: marginOptions
    readonly property alias lineOptions: lineOptions
    readonly property alias paperOptions: paperOptions
    readonly property alias simpleSwitch: simpleSwitch
    readonly property alias typefaceOptions: typefaceOptions

    signal viewChosen(var view)

    ViewOptions {
        id: pagesOptions
        width: parent.width
        heading: root.headings.pages || ""
        choices: root.viewChoices.pages || []
        value: root.view.pages
        onChosen: value => root.viewChosen({ pages: value })
    }

    ViewSteps {
        id: sizeSteps
        width: parent.width
        visible: !root.fixed
        heading: root.headings.size || ""
        steps: root.reader.sizeSteps || []
        onPressed: index => root.viewChosen({ size: root.reader.sizeSteps[index].size })
    }

    ViewOptions {
        id: marginOptions
        width: parent.width
        visible: !root.fixed
        heading: root.headings.margins || ""
        choices: root.viewChoices.margins || []
        value: root.view.margins
        onChosen: value => root.viewChosen({ margins: value })
    }

    ViewOptions {
        id: lineOptions
        width: parent.width
        visible: !root.fixed
        heading: root.headings.lines || ""
        choices: root.viewChoices.lines || []
        value: root.view.lines
        onChosen: value => root.viewChosen({ lines: value })
    }

    ViewOptions {
        id: paperOptions
        width: parent.width
        heading: root.headings.paper || ""
        choices: root.viewChoices.paper || []
        value: root.view.paper
        swatches: PagePaper.whites
        onChosen: value => root.viewChosen({ paper: value })
    }

    ViewSwitch {
        id: simpleSwitch
        width: parent.width
        visible: !root.fixed
        text: root.headings.simple || ""
        on: root.view.simple === true
        onSwitched: on => root.viewChosen({ simple: on })
    }

    ViewOptions {
        id: typefaceOptions
        width: parent.width
        visible: !root.fixed && !!root.viewChoices.typeface
        heading: root.headings.typeface || ""
        choices: root.viewChoices.typeface || []
        value: root.view.typeface
        onChosen: value => root.viewChosen({ typeface: value })
    }
}
