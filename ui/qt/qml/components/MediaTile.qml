import QtQuick
import Baander.Theme

/** A card with the picture of an album, a film or anything else to choose, and its name on the card's own surface. */
Focusable {
    id: root
    /** What a row or a grid shows: an object with the members below. */
    property var item: ({})
    property string title: root.item.title || ""
    property string subtitle: root.item.subtitle || ""
    /** Where a film or an episode goes on, for which only a `wide` tile has room. */
    property string detail: root.item.detail || ""
    property string artworkUrl: root.item.artworkUrl || ""
    /** The four covers of a playlist, in place of `artworkUrl`. */
    property var artworkUrls: root.item.artworkUrls || []
    /** `square`, `poster` or `wide`, see TileSize. */
    property string kind: "poster"

    readonly property alias size: tileSize
    readonly property alias artwork: picture
    readonly property alias caption: captionColumn

    radius: Theme.radius.lg
    implicitWidth: tileSize.width
    implicitHeight: tileSize.height
    width: implicitWidth
    height: implicitHeight

    TileSize { id: tileSize; kind: root.kind }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.card
        radius: root.radius
    }

    ArtworkImage {
        id: picture
        width: tileSize.pictureWidth
        height: tileSize.pictureHeight
        radius: root.radius
        topRightRadius: tileSize.wide ? 0 : root.radius
        bottomLeftRadius: tileSize.wide ? root.radius : 0
        bottomRightRadius: 0
        standIn: NameLetters.initialOf(root.title)
        sources: root.artworkUrls.length > 0 ? root.artworkUrls : root.artworkUrl.length > 0 ? [root.artworkUrl] : []
    }

    Column {
        id: captionColumn
        readonly property int margin: Math.round((tileSize.captionHeight - height) / 2)
        x: (tileSize.wide ? picture.width : 0) + Theme.space.sm
        y: tileSize.wide ? margin : picture.height + Math.min(Theme.space.xs, margin)
        width: root.width - x - Theme.space.sm
        spacing: tileSize.wide ? Theme.space.xs : 0

        TypeText {
            id: titleLabel
            readonly property real room: tileSize.captionHeight - (subtitleLabel.visible ? subtitleLabel.height : 0)
            width: parent.width
            text: root.title
            typeRole: tileSize.wide ? Theme.text.body : Theme.text.bodySm
            fontWeight: Theme.font.weightMedium
            color: Theme.color.foreground
            wrapMode: Text.Wrap
            maximumLineCount: tileSize.wide || 2 * titleLabel.lineHeight <= titleLabel.room ? 2 : 1
        }

        TypeText {
            id: subtitleLabel
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.caption
            color: Theme.color.mutedForeground
            wrapMode: tileSize.wide ? Text.Wrap : Text.NoWrap
            maximumLineCount: tileSize.wide ? 2 : 1
        }

        TypeText {
            width: parent.width
            visible: tileSize.wide && text.length > 0
            text: root.detail
            typeRole: Theme.text.caption
            color: Theme.color.accentText
        }
    }
}
