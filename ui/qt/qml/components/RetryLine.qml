import QtQuick
import Baander.Theme

/** Says what of a page could not be read, with the way to try again beside it, or below it where there is no room. */
FocusScope {
    id: root
    property string text: ""

    readonly property bool isNarrow: root.width < 700
    readonly property alias label: label
    readonly property alias button: button

    signal retryRequested()

    implicitHeight: button.y + button.height
    height: implicitHeight

    function focusInitial() {
        button.forceActiveFocus();
    }

    TypeText {
        id: label
        x: Theme.space.md
        width: Math.min(implicitWidth, root.width - 2 * Theme.space.md - (root.isNarrow ? 0 : button.width + Theme.space.md))
        height: root.isNarrow ? implicitHeight : button.height
        text: root.text
        typeRole: Theme.text.body
        color: Theme.color.mutedForeground
        wrapMode: Text.Wrap
        maximumLineCount: root.isNarrow ? 3 : 2
    }

    FocusButton {
        id: button
        x: root.isNarrow ? label.x : label.x + label.width + Theme.space.md
        y: root.isNarrow ? label.height + Theme.space.sm : 0
        text: "Try again"
        onActivated: root.retryRequested()
    }
}
