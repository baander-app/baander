import QtQuick
import Baander.Theme

/** The picture of an album, a film or anything else to choose, with its name below. */
Focusable {
    id: root
    /** What a row or a grid shows: an object with the members below. */
    property var item: ({})
    property string title: root.item.title || ""
    property string subtitle: root.item.subtitle || ""
    /** Where a film, an episode or a book goes on. */
    property string detail: root.item.detail || ""
    /** From 0 to 1, how much of it has been seen or heard. */
    property real progress: root.item.progress || 0
    property string artworkUrl: root.item.artworkUrl || ""
    /** The four covers of a playlist, in place of `artworkUrl`. */
    property var artworkUrls: root.item.artworkUrls || []
    /** `square`, `poster` or `wide`, see TileSize. */
    property string kind: "poster"
    property int fittedWidth: 0

    readonly property alias size: tileSize
    readonly property alias artwork: picture
    readonly property alias caption: captionColumn

    radius: Theme.radius.lg
    implicitWidth: tileSize.width
    implicitHeight: tileSize.height
    width: implicitWidth
    height: implicitHeight

    TileSize { id: tileSize; kind: root.kind; fittedWidth: root.fittedWidth }

    focusRing.offset: tileSize.ringOffset

    Accessible.role: Accessible.Button
    Accessible.name: [root.title, root.subtitle, root.detail].filter(line => line.length > 0).join(", ")
    Accessible.onPressAction: root.activated()

    ArtworkImage {
        id: picture
        width: tileSize.pictureWidth
        height: tileSize.pictureHeight
        radius: root.radius
        standIn: NameLetters.initialOf(root.title)
        icon: root.item.icon || ""
        cropY: root.item.cropY ?? 0.5
        whole: root.item.whole === true
        sources: root.artworkUrls.length > 0 ? root.artworkUrls : root.artworkUrl.length > 0 ? [root.artworkUrl] : []
    }

    /** How much of it has been seen or heard. */
    Rectangle {
        id: progressTrack
        visible: root.progress > 0
        x: Theme.space.sm
        y: picture.height - height - Theme.space.sm
        width: picture.width - 2 * Theme.space.sm
        height: 6
        radius: height / 2
        color: Theme.color.secondary

        Rectangle {
            width: Math.max(height, Math.round(parent.width * Math.min(1, root.progress)))
            height: parent.height
            radius: parent.radius
            color: Theme.color.primary
        }
    }

    Column {
        id: captionColumn
        y: picture.height + Theme.space.sm - 2
        width: root.width

        TypeText {
            id: titleLabel
            readonly property real room: tileSize.captionHeight - captionColumn.y + picture.height
                - (subtitleLabel.visible ? subtitleLabel.lineRoom : 0) - (detailLabel.visible ? detailLabel.height : 0)
            width: parent.width
            text: root.title
            typeRole: Theme.text.bodySm
            fontWeight: Theme.font.weightMedium
            color: Theme.color.foreground
            wrapMode: Text.Wrap
            maximumLineCount: 2 * titleLabel.lineHeight <= titleLabel.room ? 2 : 1
        }

        TypeText {
            id: subtitleLabel
            readonly property real lineRoom: subtitleLabel.lineHeight
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.caption
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
            // A second line where the title left it free.
            maximumLineCount: titleLabel.lineCount > 1 || detailLabel.visible ? 1 : 2
        }

        TypeText {
            id: detailLabel
            width: parent.width
            visible: text.length > 0
            text: root.detail
            typeRole: Theme.text.caption
            color: Theme.color.mutedForeground
        }
    }
}
