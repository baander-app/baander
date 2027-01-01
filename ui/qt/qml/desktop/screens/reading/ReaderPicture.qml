import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One page of the open issue: its picture, a sharper one over it once that is there, before that a small one that is enlarged,
 * or why there is none.
 */
Item {
    id: root
    property string issueId: ""
    /** The page as the state of the reader has it. */
    property var page: ({})
    /** Whether it is one of the shown pages, and not one that stands ready beside them. */
    property bool shown: false
    /** Whether its sheet says for both pages why they are missing. */
    property bool toldBySheet: false
    /** The paper that the page is shown on. */
    property alias paper: usual.paper
    property alias rests: usual.rests
    property alias pixelRatio: usual.pixelRatio

    readonly property int number: root.page.page || 0
    readonly property alias problem: problem
    readonly property alias picture: usual
    readonly property alias sharpPicture: sharp
    readonly property alias smallPicture: small
    readonly property alias waiting: waiting

    readonly property alias words: words

    signal retryRequested(int page)
    signal highlightOpened(string key)

    // The report that the usual one is there comes before that is decoded, and the small one stays so long.
    onPageChanged: if (root.page.smallPicture > 0) small.drawnWidth = root.page.smallPicture

    Accessible.role: Accessible.Graphic
    Accessible.name: String(root.page.label || "")
    Accessible.ignored: !root.shown

    // The words of the page, which a picture cannot give to a screen reader.
    Item {
        objectName: "readerPageText"
        anchors.fill: parent
        Accessible.role: Accessible.StaticText
        Accessible.name: String(root.page.text || "")
        Accessible.ignored: !root.shown || !root.page.text
    }

    DesktopSkeleton {
        anchors.fill: parent
        visible: !usual.drawn && !small.drawn && !problem.visible && !root.toldBySheet
        radius: 0
    }

    DesktopText {
        id: waiting
        objectName: "readerWaiting"
        anchors.centerIn: parent
        width: Math.max(0, parent.width - 32)
        visible: waiting.text.length > 0
        text: String(root.page.waitingText || "")
        color: DesktopTheme.color.mutedForeground
        horizontalAlignment: Text.AlignHCenter
        fit: "wrap"

        DesktopAnnouncement {
            item: waiting
            text: waiting.text
            urgent: false
        }
    }

    ReaderImage {
        id: small
        anchors.fill: parent
        issueId: root.issueId
        page: root.number
        paper: usual.paper
        rests: usual.rests
        pixelRatio: usual.pixelRatio
    }

    ReaderImage {
        id: usual
        anchors.fill: parent
        issueId: root.issueId
        page: root.number
        drawnWidth: root.page.picture || 0
        highlights: root.page.highlights || []
        onDrawnChanged: if (usual.drawn) small.drawnWidth = 0
    }

    ReaderImage {
        id: sharp
        anchors.fill: parent
        issueId: root.issueId
        page: root.number
        drawnWidth: root.page.sharpPicture || 0
        paper: usual.paper
        highlights: usual.highlights
        rests: usual.rests
        pixelRatio: usual.pixelRatio
    }

    ReaderWords {
        id: words
        anchors.fill: parent
        page: root.page
        paper: usual.paper
        inked: sharp.drawn ? sharp.inked : usual.inked
        shown: root.shown
        onHighlightOpened: key => root.highlightOpened(key)
    }

    PageProblem {
        id: problem
        anchors.fill: parent
        place: root.page
        shown: root.shown
        onRetryRequested: root.retryRequested(root.number)
    }
}
