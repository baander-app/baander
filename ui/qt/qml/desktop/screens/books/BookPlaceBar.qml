import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Where the member is in a book: the chapter, the slider over the whole book, the share, and the minutes that are left in the
 * chapter. While the slider is dragged a label at its thumb names the place, and the pages follow when it is let go. In a
 * narrow window the slider stands above the words.
 */
Item {
    id: root
    /** The state of the reader. */
    property var reader: ({})
    property bool narrow: false
    /** The share under the slider while it is dragged, or -1. */
    property real dragged: -1
    /** The name of the place there. */
    property string draggedText: ""
    readonly property real rowHeight: DesktopTheme.scaled(28)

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

    DesktopText {
        id: chapter
        objectName: "bookChapter"
        x: 0
        y: root.narrow ? slider.y + slider.height : (root.height - height) / 2
        width: root.narrow ? Math.max(0, share.x - 16) : Math.min(DesktopTheme.scaled(224), root.width * 0.3)
        text: root.reader.chapterText || ""
        typeRole: DesktopTheme.text.bodySm
    }

    DesktopSlider {
        id: slider
        objectName: "bookSlider"
        x: root.narrow ? 0 : chapter.width + 16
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
        anchors.right: time.visible ? time.left : parent.right
        anchors.rightMargin: time.visible ? 16 : 0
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
        visible: text.length > 0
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
