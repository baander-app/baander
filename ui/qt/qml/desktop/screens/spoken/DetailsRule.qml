import QtQuick
import Baander.DesktopTheme

/** The line above what only administrators see. */
Rectangle {
    width: parent ? parent.width : 0
    height: 1
    color: DesktopTheme.color.border
}
