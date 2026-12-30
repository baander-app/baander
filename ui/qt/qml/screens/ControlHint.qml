import QtQuick
import Baander.Theme
import Baander.Components

/** Says what the focused one of some controls does, for those that show only an icon. Its line is there also while it is empty. */
TypeText {
    id: root
    property var controls: []
    readonly property var focused: root.controls.find(control => control.activeFocus)

    width: parent ? parent.width : 0
    topPadding: Theme.space.xs
    height: root.lineHeight + 2 * Theme.space.xs
    text: root.focused ? root.focused.Accessible.name : ""
    typeRole: Theme.text.caption
    color: Theme.color.mutedForeground
    Accessible.ignored: true
}
