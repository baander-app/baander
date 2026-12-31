import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The first page of an issue or the cover of a book. A masthead runs to the edge of the page, so the cell shows all of it instead of cutting it. */
DesktopArtwork {
    id: root
    /** The address of the picture, or empty. */
    property string picture: ""

    source: root.picture
    whole: true
    radius: 0
    color: DesktopTheme.color.card
    iconName: "ebooks"
    iconSize: 28
}
