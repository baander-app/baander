import QtQuick
import Baander.Theme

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
    signal accepted()
    signal textEdited()

    implicitHeight: label.length > 0 ? 66 : 44
    height: implicitHeight
    width: parent ? parent.width : 0

    Text {
        id: labelText
        visible: root.label.length > 0
        width: parent.width
        text: root.label
        color: Theme.color.mutedForeground
        font.family: Theme.font.ui
        font.pixelSize: 13
        font.weight: Font.Medium
    }

    Rectangle {
        id: fieldBox
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: labelText.visible ? labelText.bottom : parent.top
        anchors.topMargin: labelText.visible ? 6 : 0
        height: 40
        radius: 8
        color: Theme.color.secondary
        border.width: 1
        border.color: input.activeFocus ? Theme.color.accentText : Theme.color.border

        TextInput {
            id: input
            objectName: root.objectNameInput
            anchors.fill: parent
            anchors.leftMargin: 12
            anchors.rightMargin: 12
            verticalAlignment: TextInput.AlignVCenter
            color: Theme.color.foreground
            selectionColor: Theme.color.primary
            selectedTextColor: Theme.color.primaryForeground
            font.family: Theme.font.ui
            font.pixelSize: 14
            echoMode: root.echoMode
            readOnly: root.readOnly
            activeFocusOnTab: true
            inputMethodHints: root.inputMethodHints
            clip: true
            onAccepted: root.accepted()
            onTextEdited: root.textEdited()
        }

        Text {
            anchors.fill: input
            anchors.leftMargin: 12
            anchors.rightMargin: 12
            verticalAlignment: Text.AlignVCenter
            visible: input.text.length === 0 && root.placeholder.length > 0
            text: root.placeholder
            color: Theme.color.mutedForeground
            font.family: Theme.font.ui
            font.pixelSize: 14
            elide: Text.ElideRight
        }
    }
}
