import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The cover of a book or a show. Covers are square or as tall as those of printed books, so the cell shows all of either. */
DesktopArtwork {
    id: root
    whole: true
    color: DesktopTheme.color.muted
    iconSize: Math.min(48, Math.round(width * 0.3))
}
