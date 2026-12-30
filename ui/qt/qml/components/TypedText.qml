import QtQuick
import Baander.Theme

/** What the keys on the screen have typed, in the look of a text field. It takes no focus, because the keys have it. */
Rectangle {
    id: root
    property string text: ""
    property string placeholder: ""
    /** A key of LucideIcons. */
    property string icon: ""

    readonly property alias label: label

    Accessible.role: Accessible.StaticText
    Accessible.name: label.text

    implicitHeight: Math.max(84, label.implicitHeight + 2 * Theme.space.sm)
    height: implicitHeight
    radius: Theme.radius.md
    color: "transparent"
    border.color: Theme.color.inputBoundary
    border.width: 2

    Icon {
        id: sign
        x: 28
        anchors.verticalCenter: parent.verticalCenter
        visible: root.icon.length > 0
        name: root.icon
        size: 40
        color: Theme.color.mutedForeground
    }

    TypeText {
        id: label
        x: sign.visible ? sign.x + sign.width + 20 : 28
        width: root.width - x - 28
        anchors.verticalCenter: parent.verticalCenter
        text: root.text.length > 0 ? root.text : root.placeholder
        typeRole: Theme.text.body
        color: root.text.length > 0 ? Theme.color.foreground : Theme.color.mutedForeground
        wrapMode: Text.Wrap
        elide: Text.ElideNone
    }
}
