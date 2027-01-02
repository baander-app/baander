import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Where the member is in a book: the chapter, the slider over the whole book, the share, and the minutes that are left in the
 * chapter. While the slider is dragged a label at its thumb names the place, and the pages follow when it is let go. Above
 * narrow pages the slider has a row of its own over the words. The way back stands before the chapter, and takes its place and
 * that of the minutes there.
 */
Item {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    property bool narrow: false
    property bool hasBack: false
    property real backWidth: 0
    /** The share under the slider while it is dragged, or -1. */
    property real dragged: -1
    /** The name of the place there. */
    property string draggedText: ""
    readonly property real rowHeight: DesktopTheme.scaled(28)

    /** The lower row of a narrow bar. */
    readonly property real lowerTop: slider.y + slider.height
    /** What the chapter and the way back have together. It stays the same, so that the slider keeps its length. */
    readonly property real wordsWidth: root.narrow ? Math.max(0, share.x - 16) : Math.min(DesktopTheme.scaled(448), root.width * 0.3)

    /** The place at the end of a wide bar, for the same reason. */
    readonly property real endWidth: DesktopTheme.scaled(232)

    readonly property alias backPlace: backPlace
    readonly property alias slider: slider
    readonly property alias label: label
    readonly property alias chapterText: chapter
    readonly property alias shareText: share
    readonly property alias timeText: time

    /** Asks the client core for the name of a share of the book, which it answers with `draggedText`. */
    signal nameAsked(real share)
    signal shareChosen(real share)
    /** A key moves by this share, and past the pages in sight in any case. */
    signal moveRequested(real by)

    /** The slider moves by a hundredth, or by a tenth with the Page keys. */
    readonly property var steps: ({
        [Qt.Key_Left]: -0.01, [Qt.Key_Down]: -0.01, [Qt.Key_PageDown]: -0.1, [Qt.Key_Right]: 0.01, [Qt.Key_Up]: 0.01, [Qt.Key_PageUp]: 0.1
    })

    function takesKey(event) {
        const step = root.steps[event.key];
        if (step === undefined || DesktopKeys.modified(event)) return false;
        const sideways = event.key === Qt.Key_Left || event.key === Qt.Key_Right;
        root.moveRequested(sideways && root.reader.rightToLeft === true ? -step : step);
        return true;
    }

    Item {
        id: backPlace
        // A short chapter leaves the way back what it does not need, and a long one at most three fifths.
        width: root.narrow || chapter.text.length === 0 ? root.wordsWidth
            : Math.max(root.wordsWidth * 0.6, root.wordsWidth - chapter.implicitWidth - 16)
        height: root.narrow ? root.height - y : root.height
        y: root.narrow ? root.lowerTop : 0
    }

    DesktopText {
        id: chapter
        objectName: "bookChapter"
        readonly property real start: root.hasBack ? root.backWidth + 16 : 0
        x: chapter.start
        y: root.narrow ? root.lowerTop + (root.height - root.lowerTop - height) / 2 : (root.height - height) / 2
        width: Math.max(0, root.wordsWidth - chapter.start)
        visible: !root.narrow || !root.hasBack
        text: root.reader.chapterText || ""
        typeRole: DesktopTheme.text.bodySm
    }

    DesktopSlider {
        id: slider
        objectName: "bookSlider"
        x: root.narrow ? 0 : root.wordsWidth + 16
        y: root.narrow ? 8 : (root.height - height) / 2
        width: Math.max(0, root.narrow ? root.width : share.x - 16 - x)
        height: root.narrow ? root.rowHeight : implicitHeight
        mirrored: root.reader.rightToLeft === true
        accessibleName: "Place in the book"
        valueText: root.dragged >= 0 ? root.draggedText : root.reader.placeText || ""
        from: 0
        to: 1
        stepSize: 0
        value: root.reader.share || 0
        takesKey: root.takesKey
        onMoved: value => {
            root.dragged = value;
            root.nameAsked(value);
        }
        onCommitted: value => {
            // A press on the thumb that moves nothing says so too.
            if (root.dragged < 0) return;
            root.dragged = -1;
            if (!slider.canceled) root.shareChosen(value);
        }
    }

    DesktopText {
        id: share
        objectName: "bookShare"
        x: root.narrow ? (time.visible ? time.x - 16 : root.width) - width : root.width - root.endWidth - 16 - width
        y: chapter.y + chapter.height / 2 - height / 2
        text: root.reader.shareText || ""
        typeRole: DesktopTheme.text.bodySm
        font.features: ({ "tnum": 1 })
    }

    DesktopText {
        id: time
        objectName: "bookTimeLeft"
        anchors.right: parent.right
        y: chapter.y + chapter.height / 2 - height / 2
        visible: text.length > 0 && (!root.narrow || !root.hasBack)
        text: root.reader.timeLeftText || ""
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }

    /** Stands above the thumb, and inside of the slider at its ends. */
    Rectangle {
        id: label
        objectName: "bookSliderLabel"
        readonly property alias text: name.text
        readonly property real at: slider.mirrored ? 1 - root.dragged : root.dragged
        x: slider.x + Math.max(0, label.at) * (slider.width - width)
        y: slider.y - height - 8
        width: Math.min(name.implicitWidth + 16, slider.width, DesktopTheme.scaled(320))
        height: name.height + 8
        visible: root.dragged >= 0
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.width: 1
        border.color: DesktopTheme.color.border

        DesktopText {
            id: name
            x: 8
            y: 4
            width: parent.width - 16
            text: root.draggedText
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.popoverForeground
            Accessible.ignored: true
        }
    }
}
