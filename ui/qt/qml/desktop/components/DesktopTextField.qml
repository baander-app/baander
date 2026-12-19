import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Typography

/**
 * Single-line text input on the desktop kit. Properties: `text`, `placeholderText`, `label`,
 * `errorText`, `readOnly`, `echoMode`, `inputMethodHints`; signals `accepted()` and
 * `escapePressed()`. Use `focusInput()` to place the input caret.
 */
FocusScope {
    id: root
    property alias text: input.text
    property alias placeholderText: input.placeholderText
    property string label: ""
    property string errorText: ""
    property alias readOnly: input.readOnly
    property alias echoMode: input.echoMode
    property alias inputMethodHints: input.inputMethodHints
    property alias acceptableInput: input.acceptableInput
    property alias validator: input.validator
    property alias maximumLength: input.maximumLength
    readonly property alias input: input
    readonly property alias background: background
    readonly property bool hasError: errorText.length > 0
    readonly property var inputRules: Typography.inputRules(DesktopTheme.text.body)
    readonly property real inputLineHeight: Typography.inputLineHeight

    signal accepted()
    signal escapePressed()

    implicitWidth: 220
    implicitHeight: column.implicitHeight
    activeFocusOnTab: true

    function focusInput() {
        input.forceActiveFocus()
        input.selectAll()
    }

    function selectAll() { input.selectAll() }
    function insert(text) { input.insert(input.length, text) }

    onActiveFocusChanged: {
        if (root.activeFocus && !input.activeFocus) input.forceActiveFocus();
    }

    Column {
        id: column
        width: parent.width
        spacing: 4

        DesktopText {
            visible: root.label.length > 0
            width: parent.width
            text: root.label
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        TextField {
            id: input
            width: parent.width
            height: Math.max(34, Math.ceil(DesktopTheme.text.body.size * Typography.inputLineHeight))
            activeFocusOnTab: false
            color: DesktopTheme.color.foreground
            placeholderTextColor: DesktopTheme.color.mutedForeground
            selectionColor: DesktopTheme.color.primary
            selectedTextColor: DesktopTheme.color.primaryForeground
            font: Typography.inputFont(DesktopTheme.text.body, DesktopTheme.font)
            leftPadding: 10
            rightPadding: 10
            topPadding: 0
            bottomPadding: 0
            verticalAlignment: TextInput.AlignVCenter
            selectByMouse: true
            onAccepted: root.accepted()
            Keys.onEscapePressed: function(event) {
                root.escapePressed()
                event.accepted = true
            }
            background: Rectangle {
                id: background
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.background
                border.width: input.activeFocus ? 2 : 1
                border.color: root.hasError ? DesktopTheme.color.destructive
                    : (input.activeFocus ? DesktopTheme.color.ring : DesktopTheme.color.inputBoundary)
            }
        }

        DesktopText {
            visible: root.hasError
            width: parent.width
            text: root.errorText
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
