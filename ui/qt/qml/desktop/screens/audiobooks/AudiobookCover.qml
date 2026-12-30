import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The cover of a book. Covers are square or as tall as those of printed books, so the cell shows all of either. */
DesktopArtwork {
    id: root
    property var book: null

    source: root.book && root.book.coverUrl ? String(root.book.coverUrl) : ""
    whole: true
    color: DesktopTheme.color.muted
    iconName: "audiobook"
    iconSize: Math.min(48, Math.round(width * 0.3))
}
