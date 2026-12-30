import QtQuick
import Baander.Theme

/**
 * How large a tile is. Its shape follows the kind of picture: `square` for covers and photos, `poster` for films, series
 * and books, and `wide` for a still of a film or an episode that somebody is in the middle of. The name is below. A
 * `station` is a card with its name beside the picture.
 */
QtObject {
    id: root
    property string kind: "poster"

    readonly property bool wide: root.kind === "wide"
    readonly property bool square: root.kind === "square"
    readonly property bool station: root.kind === "station"
    /** Covers and stills in one row have the same height. */
    readonly property int pictureHeight: root.station ? 96 : root.kind === "poster" ? Theme.tile.posterHeight : Theme.tile.squareHeight
    readonly property int pictureWidth: root.station ? 96 : root.wide ? Math.round(root.pictureHeight * 16 / 9)
        : root.square ? Theme.tile.squareWidth : Theme.tile.posterWidth
    /** Room for a title of two lines with a line below it, and in Burmese, the script with the tallest lines, for one each. */
    readonly property int captionHeight: root.station ? 0 : Theme.space.xl3
    readonly property int width: root.station ? Math.round(Theme.tile.squareHeight * 16 / 9) : root.pictureWidth
    readonly property int height: root.station ? 152 : root.pictureHeight + root.captionHeight

    /** Between the focused tile and its ring, so that the ring does not touch the name. */
    readonly property int ringOffset: root.station ? Theme.focus.ringOffset : 6
    /** How far a focused tile reaches out of its place, with its growth and its ring. It stays within the gap to its neighbours. */
    readonly property int reachX: root.reach(root.width)
    readonly property int reachY: root.reach(root.height)

    function reach(length: int): int {
        return Math.ceil(length * (Theme.focus.scale - 1) / 2 + (root.ringOffset + Theme.focus.ringWidth) * Theme.focus.scale);
    }
}
