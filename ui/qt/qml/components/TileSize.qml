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
    /** The width that a grid gives its tiles, or 0 for the one of their kind. */
    property int fittedWidth: 0

    readonly property bool wide: root.kind === "wide"
    readonly property bool square: root.kind === "square"
    readonly property bool station: root.kind === "station"
    /** The height of a picture for each pixel of its width. */
    readonly property real shape: root.wide ? 9 / 16 : root.square || root.station ? 1 : Theme.tile.posterHeight / Theme.tile.posterWidth
    /** The width that all tiles of the kind have in a row. Covers and stills have the same height there. */
    readonly property int kindWidth: root.wide ? Math.round(Theme.tile.squareHeight * 16 / 9) : root.square ? Theme.tile.squareWidth : Theme.tile.posterWidth
    readonly property int pictureWidth: root.station ? 96 : root.fittedWidth || root.kindWidth
    readonly property int pictureHeight: Math.round(root.pictureWidth * root.shape)
    /** Room for a title of two lines with a line below it, and in Burmese, the script with the tallest lines, for one each. */
    readonly property int captionHeight: root.station ? 0 : Theme.space.xl3
    readonly property int width: root.station ? Math.round(Theme.tile.squareHeight * 16 / 9) : root.pictureWidth
    readonly property int height: root.station ? 152 : root.pictureHeight + root.captionHeight

    /** Between the focused tile and its ring, so that the ring does not touch the name. */
    readonly property int ringOffset: root.station ? Theme.focus.ringOffset : 6
    /** How far a focused tile reaches out of its place, with its growth and its ring. It stays within the gap to its neighbours. */
    readonly property int reachX: root.reach(root.width)
    readonly property int reachY: root.reach(root.height)

    /** How many tiles fill `room` when each is about as wide as its kind is. */
    function columnsIn(room: int): int {
        return Math.max(1, Math.round((room + Theme.tile.gap) / (root.kindWidth + Theme.tile.gap)));
    }

    /** The width that each of them has then. */
    function widthIn(room: int): int {
        return Math.max(1, Math.floor((room + Theme.tile.gap) / root.columnsIn(room)) - Theme.tile.gap);
    }

    function reach(length: int): int {
        return Math.ceil(length * (Theme.focus.scale - 1) / 2 + (root.ringOffset + Theme.focus.ringWidth) * Theme.focus.scale);
    }
}
