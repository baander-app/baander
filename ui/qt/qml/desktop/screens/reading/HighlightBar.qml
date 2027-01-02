import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What a member does with the selected words, or with a highlight that is open: copying and searching them, a colour, a note,
 * removing it. Its buttons are words where the pages have room for them, and icons otherwise.
 * It stands above them, or below them where there is no room, and never over the bars of the reader.
 */
FocusScope {
    id: root
    /** `selection` of the reader's state, or null. */
    property var selection: null
    /** The colours with their names, in their order. */
    property var colors: []
    /** What the button for the search says, or empty without one. */
    property string searchText: ""
    /** The paper of the page, whose colours the buttons show. */
    property string paper: ""
    /** The selected words in the coordinates of the parent. */
    property rect place: Qt.rect(0, 0, 0, 0)
    /** The part of the parent that it may cover, from top to bottom. */
    property real from: 0
    property real to: parent ? parent.height : 0

    readonly property bool hasWords: root.parent !== null && root.parent.width >= DesktopTheme.scaled(480)
    readonly property bool isHighlight: root.selection !== null && root.selection.kind === "highlight"
    readonly property string problemText: root.selection !== null ? String(root.selection.problemText || "") : ""
    readonly property var ink: PagePaper.inkOf(root.paper)
    readonly property alias copyButton: copyButton
    readonly property alias colorButtons: colorButtons
    readonly property alias noteButton: noteButton
    readonly property alias removeButton: removeButton
    readonly property alias searchButton: searchButton
    readonly property alias problem: problem

    signal copyRequested()
    signal colorChosen(string color)
    signal noteRequested()
    signal searchRequested()
    signal removeRequested()
    /** It has gone while it had the keys. */
    signal vanished()

    function takeFocus() { copyButton.forceActiveFocus(Qt.TabFocusReason); }

    // Under the pointer or the finger that still selects it would be in the way.
    visible: root.selection !== null && root.selection.moving !== true
    width: body.width + 8
    height: body.height + 8
    x: Math.round(Math.max(8, Math.min(parent.width - width - 8, root.place.x + (root.place.width - width) / 2)))
    y: {
        const above = root.place.y - height - 12;
        const below = root.place.y + root.place.height + 12;
        if (above >= root.from) return Math.round(above);
        // Words that fill the page have it over them.
        return Math.round(Math.max(root.from, Math.min(root.to - height, below)));
    }

    Accessible.role: Accessible.ToolBar
    Accessible.name: root.isHighlight ? "Highlight" : "Selected words"

    onVisibleChanged: if (!root.visible && root.activeFocus) root.vanished()
    // A dialog gives the keys back to the button that has opened it.
    onActiveFocusChanged: if (!root.visible && root.activeFocus) root.vanished()

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.width: 1
        border.color: DesktopTheme.color.border

        // The page below takes no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    Column {
        id: body
        x: 4
        y: 4
        spacing: 4

        Row {
            id: buttons
            spacing: 4

            ArrowGroup {}

            ReaderTool {
                id: copyButton
                objectName: "highlightCopy"
                icon: "copy"
                action: "Copy"
                word: "Copy"
                shortcut: "Ctrl+C"
                showsWord: root.hasWords
                onClicked: root.copyRequested()
            }

            ReaderTool {
                id: searchButton
                objectName: "highlightSearch"
                visible: root.searchText.length > 0
                icon: "search"
                action: root.searchText
                word: "Search"
                showsWord: root.hasWords
                onClicked: root.searchRequested()
            }

            Repeater {
                id: colorButtons
                model: root.colors

                delegate: DesktopIconButton {
                    id: colorButton
                    required property var modelData
                    readonly property var ink: root.ink[colorButton.modelData.value]
                    objectName: "highlight-" + colorButton.modelData.value
                    tooltip: colorButton.modelData.label
                    variant: "ghost"
                    twoState: root.isHighlight
                    checked: root.isHighlight && root.selection.color === colorButton.modelData.value
                    enabled: root.problemText.length === 0
                    onClicked: root.colorChosen(colorButton.modelData.value)

                    ColorSign {
                        anchors.centerIn: parent
                        width: 18
                        ink: colorButton.ink
                    }
                }
            }

            ReaderTool {
                id: noteButton
                objectName: "highlightNote"
                icon: "pencil"
                action: root.selection !== null ? root.selection.noteLabel || "" : ""
                word: "Note"
                showsWord: root.hasWords
                enabled: root.problemText.length === 0
                onClicked: root.noteRequested()
            }

            ReaderTool {
                id: removeButton
                objectName: "highlightRemove"
                visible: root.selection !== null && root.selection.removable === true
                icon: "trash"
                action: "Remove the highlight"
                word: "Remove"
                showsWord: root.hasWords
                onClicked: root.removeRequested()
            }
        }

        DesktopErrorText {
            id: problem
            objectName: "highlightProblem"
            x: 8
            width: buttons.width - 16
            text: root.problemText
            typeRole: DesktopTheme.text.caption
        }
    }
}
