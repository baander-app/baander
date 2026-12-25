import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Typography

Item {
    id: root
    property string label: ""
    property string placeholder: ""
    property alias text: input.text
    property alias input: input
    property int echoMode: TextInput.Normal
    property bool readOnly: false
    property int inputMethodHints: Qt.ImhNone
    property string objectNameInput: root.objectName.length > 0 ? root.objectName + "Input" : ""
    readonly property var inputRules: Typography.inputRules(DesktopTheme.text.body)
    readonly property real inputLineHeight: Typography.inputLineHeight
    signal accepted()
    signal textEdited()

    implicitHeight: fieldBox.y + fieldBox.height + 4
    height: implicitHeight
    width: parent ? parent.width : 0

    DesktopText {
        id: labelText
        visible: root.label.length > 0
        width: parent.width
        text: root.label
        Accessible.ignored: true
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    Rectangle {
        id: fieldBox
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: labelText.visible ? labelText.bottom : parent.top
        anchors.topMargin: labelText.visible ? 6 : 0
        height: Math.max(40, Math.ceil(DesktopTheme.text.body.size * Typography.inputLineHeight))
        radius: 8
        color: DesktopTheme.color.secondary
        border.width: 1
        border.color: input.activeFocus ? DesktopTheme.color.accentText : DesktopTheme.color.border

        TextInput {
            id: input
            readonly property string accessibleLabel: root.label.length > 0 ? root.label : root.placeholder
            objectName: root.objectNameInput
            anchors.fill: parent
            anchors.leftMargin: 12
            anchors.rightMargin: 12
            verticalAlignment: TextInput.AlignVCenter
            color: DesktopTheme.color.foreground
            selectionColor: DesktopTheme.color.primary
            selectedTextColor: DesktopTheme.color.primaryForeground
            font: Typography.inputFont(DesktopTheme.text.body, DesktopTheme.font)
            echoMode: root.echoMode
            readOnly: root.readOnly
            activeFocusOnTab: true
            Accessible.role: Accessible.EditableText
            Accessible.name: input.accessibleLabel
            // Qt hides the name of a field whose text is a password.
            Accessible.description: input.echoMode === TextInput.Password ? input.accessibleLabel : ""
            Accessible.editable: !root.readOnly
            Accessible.readOnly: root.readOnly
            inputMethodHints: root.inputMethodHints
            clip: true
            onAccepted: root.accepted()
            onTextEdited: root.textEdited()
        }

        DesktopText {
            anchors.fill: input
            anchors.leftMargin: 12
            anchors.rightMargin: 12
            verticalAlignment: Text.AlignVCenter
            visible: input.text.length === 0 && root.placeholder.length > 0
            text: root.placeholder
            Accessible.ignored: true
            typeRole: DesktopTheme.text.body
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }
}
