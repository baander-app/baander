import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The first page of an issue. Mastheads run to the edge of the page, so the cell shows all of it instead of cutting it. */
DesktopArtwork {
    id: root
    property var issue: null

    source: root.issue && root.issue.coverUrl ? String(root.issue.coverUrl) : ""
    whole: true
    radius: 0
    color: DesktopTheme.color.card
    iconName: "ebooks"
    iconSize: 28
}
