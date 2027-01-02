import QtQuick
import Baander.Desktop.Components

/**
 * What lies on the words of a page: the member's highlights, the finds of the search, the selected words and the word
 * cursor of the keyboard. The client core has their boxes as shares of the page, so they stay on their words in every size.
 */
Item {
    id: root
    /** The page as the state of the reader has it. */
    property var page: ({})
    /** The paper under the marks. */
    property string paper: ""
    /** The keys of the highlights whose fill the picture of the page has. */
    property var inked: []
    /** Whether it is one of the shown pages, and not one that stands ready beside them. */
    property bool shown: false

    readonly property var ink: PagePaper.inkOf(root.paper)
    readonly property var cursor: root.page.cursor || null
    readonly property alias highlights: highlights
    readonly property alias finds: finds
    readonly property alias selection: selection
    readonly property alias cursorFrame: cursorFrame

    /** A screen reader presses the highlight of this key. */
    signal highlightOpened(string key)

    Repeater {
        id: highlights
        model: DesktopRowModel {
            items: root.page.highlights || []
            keyField: "key"
        }

        delegate: MarkedArea {
            id: highlight
            readonly property var mark: JSON.parse(model.json)
            readonly property var ink: root.ink[highlight.mark.color]
            readonly property alias lines: lines

            anchors.fill: parent
            boxes: highlight.mark.boxes
            // It shows at once, and hands over to the picture without a change on white paper.
            color: root.inked.includes(highlight.mark.key) ? "transparent" : highlight.ink.fill
            Accessible.role: Accessible.Button
            Accessible.name: highlight.mark.label
            Accessible.ignored: !root.shown
            Accessible.onPressAction: root.highlightOpened(highlight.mark.key)

            // Shows the colour where the page is dark or coloured itself. Small words keep their descenders.
            Repeater {
                id: lines
                model: highlight.areas

                delegate: Rectangle {
                    id: line
                    required property rect modelData
                    x: modelData.x
                    y: modelData.y + modelData.height - height
                    width: modelData.width
                    height: Math.max(1, Math.min(2, modelData.height / 8))
                    color: highlight.ink.line

                    // Around the words while the bar of the highlight is open. A stronger fill would hide them.
                    Rectangle {
                        visible: highlight.mark.chosen
                        x: -2
                        y: line.height - height + 2
                        width: line.width + 4
                        height: line.modelData.height + 4
                        radius: 3
                        color: "transparent"
                        border.width: 2
                        border.color: highlight.ink.line
                    }
                }
            }
        }
    }

    Repeater {
        id: finds
        model: DesktopRowModel {
            items: root.page.finds || []
            keyField: "key"
        }

        delegate: Item {
            id: find
            readonly property var boxes: JSON.parse(model.json).boxes
            readonly property alias lines: outlines
            readonly property alias fill: fill

            anchors.fill: parent

            MarkedArea {
                id: fill
                anchors.fill: parent
                boxes: root.page.findsChosen === true ? find.boxes : []
                color: Qt.alpha(root.ink.find, 0.2)
            }

            Repeater {
                id: outlines
                model: find.boxes

                delegate: MarkOutline {
                    required property var modelData
                    box: modelData
                    chosen: root.page.findsChosen === true
                    border.color: root.ink.find
                    edge: root.ink.edge
                }
            }
        }
    }

    MarkedArea {
        id: selection
        anchors.fill: parent
        boxes: root.page.selected || []
        color: root.ink.selection
    }

    MarkOutline {
        id: cursorFrame
        objectName: "readerWordCursor"
        visible: root.cursor !== null
        box: root.cursor || ({ left: 0, top: 0, width: 0, height: 0 })
        border.color: root.ink.cursor
        edge: root.ink.edge
    }
}
