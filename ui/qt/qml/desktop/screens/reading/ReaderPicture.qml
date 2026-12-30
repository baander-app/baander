import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One page of the open issue: its picture, a sharper one over it once that is there, or why there is none. */
Item {
    id: root
    property string issueId: ""
    /** The page as the state of the reader has it. */
    property var page: ({})
    /** Whether it is one of the shown pages, and not one that stands ready beside them. */
    property bool shown: false
    /** The paper that the page is shown on. */
    property alias paper: usual.paper
    property alias rests: usual.rests
    property alias pixelRatio: usual.pixelRatio

    readonly property int number: root.page.page || 0
    readonly property string problemText: String(root.page.problemText || "")
    readonly property alias picture: usual
    readonly property alias sharpPicture: sharp
    readonly property alias retryButton: retryButton

    readonly property alias words: words

    signal retryRequested(int page)
    signal highlightOpened(string key)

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
        visible: !usual.drawn && root.problemText.length === 0
        radius: 0
    }

    ReaderImage {
        id: usual
        anchors.fill: parent
        issueId: root.issueId
        page: root.number
        drawnWidth: root.page.picture || 0
        highlights: root.page.highlights || []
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

    Rectangle {
        anchors.fill: parent
        visible: root.problemText.length > 0
        color: DesktopTheme.color.card

        Column {
            anchors.centerIn: parent
            width: Math.max(0, Math.min(320, parent.width - 32))
            spacing: 16

            DesktopErrorText {
                width: parent.width
                text: root.problemText
                // Those that stand ready beside the shown pages say nothing yet.
                failed: root.shown
                typeRole: DesktopTheme.text.body
                horizontalAlignment: Text.AlignHCenter
            }

            DesktopButton {
                id: retryButton
                objectName: "readerRetryPage"
                anchors.horizontalCenter: parent.horizontalCenter
                visible: root.page.mayRetry === true
                text: "Retry"
                Accessible.name: "Retry page " + root.number
                Accessible.ignored: !root.shown
                variant: "ghost"
                onClicked: root.retryRequested(root.number)
            }
        }
    }
}
