import QtQuick
import Baander.Theme

/**
 * How large a tile is. Its shape follows the kind of picture: `square` for covers and photos, `poster` for films and
 * series, each with the name below the picture, and `wide` for a film or an episode that somebody is in the middle of,
 * whose poster has more than a name beside it.
 */
QtObject {
    id: root
    property string kind: "poster"

    readonly property bool wide: root.kind === "wide"
    readonly property bool square: root.kind === "square"
    readonly property int pictureHeight: root.wide ? Theme.tile.wideHeight : root.square ? Theme.tile.squareHeight : Theme.tile.posterHeight
    readonly property int pictureWidth: root.wide ? Math.round(Theme.tile.wideHeight * Theme.tile.posterWidth / Theme.tile.posterHeight)
        : root.square ? Theme.tile.squareWidth : Theme.tile.posterWidth
    /** Room for a title of two lines with a line below it, and in Burmese, the script with the tallest lines, for one each. */
    readonly property int captionHeight: root.wide ? root.pictureHeight : Theme.space.xl3
    readonly property int width: root.wide ? Theme.tile.wideWidth : root.pictureWidth
    readonly property int height: root.wide ? root.pictureHeight : root.pictureHeight + root.captionHeight

    /** How far a focused tile reaches out of its place, with its growth and its ring. It stays within the gap to its neighbours. */
    readonly property int reachX: root.reach(root.width)
    readonly property int reachY: root.reach(root.height)

    function reach(length: int): int {
        return Math.ceil(length * (Theme.focus.scale - 1) / 2 + (Theme.focus.ringOffset + Theme.focus.ringWidth) * Theme.focus.scale);
    }
}
