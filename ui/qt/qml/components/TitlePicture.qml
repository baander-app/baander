import QtQuick

/** The picture at the left of a movie's or a series' page: the poster, or without one the backdrop, or a tile with the initial. */
ArtworkImage {
    id: root
    property string title: ""
    property string posterUrl: ""
    property string backdropUrl: ""
    /** The width of a poster, and of a backdrop. */
    property int posterWidth: 0
    property int backdropWidth: root.posterWidth

    readonly property bool showsBackdrop: root.posterUrl.length === 0 && root.backdropUrl.length > 0

    width: root.showsBackdrop ? root.backdropWidth : root.posterWidth
    height: Math.round(root.showsBackdrop ? width * 9 / 16 : width * 3 / 2)
    source: root.posterUrl || root.backdropUrl
    standIn: NameLetters.initialOf(root.title)
}
