import QtQuick
import Baander.Theme
import Baander.Components

/** A line of the settings: what it is about, a word below it where the title does not say enough, and how it is set at the right. */
Focusable {
    id: root
    property string title: ""
    property string subtitle: ""
    property string value: ""
    property int subtitleLines: 2
    /** It switches something on and off, which a screen reader then says. */
    property bool checkable: false
    property bool checked: false

    readonly property alias titleText: titleLabel
    readonly property alias valueText: valueLabel

    grows: false
    radius: Theme.radius.md
    implicitHeight: Math.max(88, texts.height + 2 * Theme.space.sm)
    height: implicitHeight

    Accessible.role: root.checkable ? Accessible.CheckBox : Accessible.Button
    Accessible.name: root.checkable || root.value.length === 0 ? root.title : root.title + ", " + root.value
    Accessible.description: root.subtitle
    Accessible.checkable: root.checkable
    Accessible.checked: root.checked
    Accessible.onPressAction: root.activated()
    Accessible.onToggleAction: root.activated()

    Column {
        id: texts
        x: Theme.space.sm
        width: root.width - 2 * Theme.space.sm - (valueLabel.width > 0 ? valueLabel.width + Theme.space.md : 0)
        anchors.verticalCenter: parent.verticalCenter

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.body
        }

        TypeText {
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: root.subtitleLines > 1 ? Text.Wrap : Text.NoWrap
            maximumLineCount: root.subtitleLines
        }
    }

    TypeText {
        id: valueLabel
        anchors.right: parent.right
        anchors.rightMargin: Theme.space.sm
        anchors.verticalCenter: parent.verticalCenter
        width: Math.min(implicitWidth, root.width / 2)
        text: root.value
        typeRole: Theme.text.body
        color: Theme.color.mutedForeground
        horizontalAlignment: Text.AlignRight
    }
}
