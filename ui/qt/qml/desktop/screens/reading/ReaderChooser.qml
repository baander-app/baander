import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The slider and the page field of the reader, behind the place of the way back. Each pair of pages is one step of the slider.
 * While it is dragged, both tell the pages that it would open.
 */
Row {
    id: root
    property int pageCount: 1
    /** Where the slider stands, counted from 1, and how many steps it has. */
    property int step: 1
    property int stepCount: 1
    /** What the field shows while nobody types in it, which are both numbers of a pair. */
    property string pageText: ""
    /** Whether two pages can stand side by side, for which the field keeps its width. */
    property bool hasPairs: false
    /** What is shown, in words. */
    property string shownText: ""
    property bool rightToLeft: false
    /** The step under the slider while it is dragged, 0 otherwise. */
    property int dragged: 0
    /** `pageText` and `shownText` of that one. */
    property var draggedName: ({ pageText: "", shownText: "" })
    /** What was typed into the field, until it is taken or given up. */
    property string typed: ""

    /** What stands before the slider. Its place is kept free, so that the slider keeps its length under a pointer. */
    property real before: 0
    /** What stands behind the page field. */
    property real after: 0

    readonly property alias slider: slider
    readonly property alias field: field

    /** Asks the client core for `draggedName`. */
    signal nameAsked(int step)
    signal stepChosen(int step)
    signal pageChosen(int page)
    /** The keys go back to the pages. */
    signal done()

    spacing: 16

    function takeTyped() {
        const wanted = parseInt(root.typed, 10);
        root.typed = "";
        if (!isNaN(wanted)) root.pageChosen(wanted);
    }

    Item {
        width: root.before
        height: 1
        visible: root.before > 0
    }

    DesktopSlider {
        id: slider
        objectName: "readerSlider"
        anchors.verticalCenter: parent.verticalCenter
        width: Math.max(0, root.width - numbers.width - root.spacing - (root.before > 0 ? root.before + root.spacing : 0) - (root.after > 0 ? root.after + root.spacing : 0))
        visible: root.pageCount > 1
        mirrored: root.rightToLeft
        accessibleName: "Page"
        valueText: root.dragged > 0 ? root.draggedName.shownText : root.shownText
        from: 1
        to: Math.max(2, root.stepCount)
        value: root.step
        onMoved: value => {
            const step = Math.round(value);
            root.nameAsked(step);
            root.dragged = step;
        }
        onCommitted: value => {
            root.dragged = 0;
            root.stepChosen(Math.round(value));
        }
    }

    Row {
        id: numbers
        anchors.verticalCenter: parent.verticalCenter
        spacing: 8

        DesktopTextField {
            id: field
            objectName: "readerPageField"
            anchors.verticalCenter: parent.verticalCenter
            width: Math.max(DesktopTheme.scaled(56), Math.ceil(widest.advanceWidth) + field.input.leftPadding + field.input.rightPadding + 4)
            accessibleName: "Page number"
            accessibleDescription: root.shownText
            inputMethodHints: Qt.ImhDigitsOnly
            onAccepted: {
                root.takeTyped();
                root.done();
            }
            onActiveFocusChanged: {
                if (activeFocus) selectAll();
                else root.takeTyped();
            }
            Keys.onEscapePressed: {
                root.typed = "";
                root.done();
            }

            TextMetrics {
                id: widest
                readonly property string number: "0".repeat(String(root.pageCount).length)
                font: field.input.font
                text: root.hasPairs ? widest.number + "–" + widest.number : widest.number
            }

            Binding {
                target: field
                property: "text"
                value: root.dragged > 0 ? root.draggedName.pageText : root.pageText
                when: root.typed.length === 0
                restoreMode: Binding.RestoreNone
            }
            Connections {
                target: field.input
                function onTextEdited() { root.typed = field.text; }
            }
        }

        DesktopText {
            anchors.verticalCenter: parent.verticalCenter
            text: "of " + root.pageCount
            typeRole: DesktopTheme.text.monoSm
        }
    }
}
