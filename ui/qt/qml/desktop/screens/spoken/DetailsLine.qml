import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A line of text in the details of an item, which is not there while it is empty. */
DesktopText {
    id: root
    /** A fact beside the names, in a smaller and muted text. */
    property bool quiet: false

    width: parent ? parent.width : 0
    visible: text.length > 0
    typeRole: root.quiet ? DesktopTheme.text.caption : DesktopTheme.text.bodySm
    color: root.quiet ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground
    fit: "wrap"
}
