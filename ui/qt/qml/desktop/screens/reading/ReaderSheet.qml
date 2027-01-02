import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The pages of one sheet side by side, or why none of them came. */
Item {
    id: root
    /** As the state of the reader has it. */
    property var sheet: ({})
    property string issueId: ""
    property string paper: ""
    /** Whether its pages are shown, and do not stand ready beside the shown ones. */
    property bool shown: false
    /** Whether the pages stand still, so that they can be drawn for their size. */
    property bool rests: true
    property real pixelRatio: 1

    /** Asks the open reader for `name` with these parameters. */
    signal acted(string name, var parameters)

    objectName: "readerPaper"

    /** At the edge of a pixel of the screen, where the letters of a page are clear. */
    function snapped(place) { return Math.round(place * root.pixelRatio) / root.pixelRatio; }

    Repeater {
        model: DesktopRowModel {
            keyField: "page"
            items: root.sheet.pages
        }

        delegate: ReaderPicture {
            // As a share of the sheet, so that it follows the sheet while that moves to its size.
            objectName: "readerPage-" + page.page
            x: root.snapped(root.width * page.left / root.sheet.width)
            width: root.snapped(root.width * (page.left + page.width) / root.sheet.width) - x
            height: root.height
            issueId: root.issueId
            page: JSON.parse(model.json)
            shown: root.shown
            toldBySheet: problem.visible
            paper: root.paper
            rests: root.rests
            pixelRatio: root.pixelRatio
            onRetryRequested: number => root.acted("retryPage", { page: number })
            onHighlightOpened: key => root.acted("openHighlight", { key: key })
        }
    }

    PageProblem {
        id: problem
        objectName: "readerSheetProblem"
        anchors.fill: parent
        place: root.sheet
        shown: root.shown
        onRetryRequested: root.acted("retryShown", {})
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -1
        color: "transparent"
        border.width: 1
        border.color: DesktopTheme.color.border
    }
}
