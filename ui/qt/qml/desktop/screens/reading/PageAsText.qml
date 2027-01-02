import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The words of the shown pages as paragraphs that flow into the window, in the place of the pages and on their paper. */
Rectangle {
    id: root
    /** `text` of the reader's state, or null. */
    property var text: null
    property string paper: ""
    /** What the bars cover. */
    property real above: 0
    property real below: 0
    property bool hasPrevious: false
    property bool hasNext: false

    readonly property color ink: root.paper === "inverted" ? PagePaper.whites.printed : PagePaper.whites.inverted
    readonly property real size: root.text !== null ? root.text.size : 0
    /** The first page, at whose change the text begins anew. */
    readonly property int first: root.text !== null && root.text.pages.length > 0 ? root.text.pages[0].page : 0
    readonly property bool atStart: flick.contentY <= 0
    readonly property bool atEnd: flick.contentY >= flick.contentHeight - flick.height - 1
    readonly property alias flickable: flick
    readonly property alias pages: pages
    readonly property alias message: message
    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton
    readonly property alias hands: hands

    signal turned(int step)
    /** What a hand does on the text, in the words of the client core. */
    signal acted(string name, var parameters)

    visible: root.text !== null
    color: PagePaper.whites[root.paper] || PagePaper.whites.printed
    onFirstChanged: {
        glide.stop();
        flick.contentY = 0;
    }

    /** Moves the text by a share of the window. */
    function moveBy(share) {
        const from = glide.running ? glide.to : flick.contentY;
        glide.stop();
        glide.to = Math.max(0, Math.min(flick.contentHeight - flick.height, from + share * flick.height));
        if (DesktopTheme.reducedMotion) flick.contentY = glide.to;
        else glide.start();
    }

    NumberAnimation {
        id: glide
        target: flick
        property: "contentY"
        duration: 120
        easing.type: Easing.OutQuad
    }

    component Words: DesktopText {
        fit: "wrap"
        color: root.ink
        readingSize: root.size
    }

    Flickable {
        id: flick
        objectName: "readerText"
        anchors.fill: parent
        contentWidth: width
        contentHeight: column.y + column.height + root.below + 32
        boundsBehavior: Flickable.StopAtBounds
        onMovementStarted: glide.stop()

        // Takes a finger only until the text scrolls with it.
        ReaderHands {
            id: hands
            y: flick.contentY
            width: flick.width
            height: flick.height
            leavesWheel: true
            onActed: (name, parameters) => root.acted(name, parameters)
        }

        Column {
            id: column
            x: Math.max(24, (flick.width - width) / 2)
            y: root.above + 24
            // A line has as many letters as in a book.
            width: Math.min(38 * root.size, flick.width - 48)

            Repeater {
                id: pages
                model: root.text !== null ? root.text.pages : []

                delegate: Column {
                    id: page
                    required property var modelData
                    required property int index
                    width: column.width
                    topPadding: page.index > 0 ? 32 : 0

                    DesktopText {
                        width: parent.width
                        text: page.modelData.title
                        heading: true
                        typeRole: DesktopTheme.text.bodySm
                        color: root.ink
                        opacity: 0.7
                        bottomPadding: 16
                    }

                    Words {
                        width: parent.width
                        visible: text.length > 0
                        text: page.modelData.message
                    }

                    Repeater {
                        model: page.modelData.paragraphs
                        delegate: Words {
                            required property string modelData
                            width: page.width
                            text: modelData
                            bottomPadding: root.size
                        }
                    }
                }
            }

            Words {
                id: message
                width: parent.width
                visible: text.length > 0
                text: root.text !== null ? root.text.message : ""
            }

            Item {
                width: parent.width
                height: previousButton.height + 32

                DesktopButton {
                    id: previousButton
                    objectName: "readerTextPrevious"
                    anchors.left: parent.left
                    anchors.bottom: parent.bottom
                    text: "Previous page"
                    visible: root.hasPrevious
                    onClicked: root.turned(-1)
                }

                DesktopButton {
                    id: nextButton
                    objectName: "readerTextNext"
                    anchors.right: parent.right
                    anchors.bottom: parent.bottom
                    text: "Next page"
                    visible: root.hasNext
                    onClicked: root.turned(1)
                }
            }
        }
    }
}
