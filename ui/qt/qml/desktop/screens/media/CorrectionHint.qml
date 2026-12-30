import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A muted line in the form of a correction. */
DesktopText {
    typeRole: DesktopTheme.text.caption
    color: DesktopTheme.color.mutedForeground
    fit: "wrap"
}
