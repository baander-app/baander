import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The words of the shown pages as paragraphs and headlines that flow into the window, in the place of the pages and on their
 * paper. A step to the finds of a page brings the first of them to the middle.
 */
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
    /** The page whose finds somebody has stepped to, or 0. */
    readonly property int chosen: root.text !== null ? root.text.pages.find(page => page.findsChosen === true)?.page ?? 0 : 0
    /** Whether its first find has yet to come into sight. */
    property bool seeks: false
    /** As text, because the reader reports more than the words, and another model would make them anew. */
    readonly property string content: JSON.stringify(root.text !== null ? root.text.pages : [])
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
    onChosenChanged: {
        root.seeks = root.chosen > 0;
        root.seek();
    }

    /** Brings the first find of the chosen page to the middle, once it has its place. */
    function seek() { if (root.seeks) Qt.callLater(root.showFind); }

    function showFind() {
        const index = root.text !== null && root.seeks ? root.text.pages.findIndex(page => page.page === root.chosen) : -1;
        const page = index >= 0 ? pages.itemAt(index) : null;
        const paragraphs = Array.from({ length: page ? page.paragraphs.count : 0 }, (_, at) => page.paragraphs.itemAt(at));
        const find = paragraphs.find(paragraph => paragraph.find !== null)?.find;
        if (!find) return;
        root.seeks = false;
        // A new paragraph has its place only with the next frame.
        for (const one of [...paragraphs, page, column]) one.forceLayout();
        glide.stop();
        const middle = find.mapToItem(flick.contentItem, 0, find.height / 2).y;
        flick.contentY = Math.max(0, Math.min(flick.contentHeight - flick.height, middle - flick.height / 2));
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
                model: JSON.parse(root.content)

                delegate: Column {
                    id: page
                    required property var modelData
                    required property int index
                    readonly property alias paragraphs: paragraphs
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
                        id: paragraphs
                        model: page.modelData.paragraphs
                        delegate: Column {
                            id: place
                            required property var modelData
                            required property int index
                            /** The first find in it, or null. */
                            readonly property Item find: read.finds.count > 0 ? read.finds.itemAt(0) : null
                            readonly property alias read: read
                            onFindChanged: root.seek()
                            width: page.width
                            // A headline stands apart from what is before it.
                            topPadding: read.headline && place.index > 0 ? 1.2 * read.letters - root.size : 0
                            bottomPadding: read.headline ? 0.5 * read.letters : root.size

                            ReadParagraph {
                                id: read
                                width: place.width
                                paragraph: place.modelData
                                size: root.size
                                paper: root.paper
                                color: root.ink
                            }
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
