import QtQuick
import Baander.DesktopTheme

/** A labelled value, stacked. An empty value shows a dash. */
Column {
    id: root
    property string label: ""
    property string value: ""
    readonly property string text: root.value

    width: parent ? parent.width : 0
    spacing: 2

    DesktopText {
        text: root.label.toUpperCase()
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    DesktopText {
        width: parent.width
        text: root.value.length > 0 ? root.value : "—"
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.foreground
        // A file path has no spaces to break at.
        wrapMode: Text.Wrap
        elide: Text.ElideNone
    }
}
