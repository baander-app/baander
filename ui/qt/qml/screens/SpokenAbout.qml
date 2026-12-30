import QtQuick
import Baander.Theme
import Baander.Components

/** What a book or a show is, at the left of what it holds: its cover, its name, the page's own `lines` and buttons, and its description as far as there is room. */
Item {
    id: root
    property string title: ""
    property string coverUrl: ""
    property string icon: ""
    property string description: ""
    default property alias lines: lines.data

    readonly property alias titleText: titleLabel
    readonly property alias descriptionText: descriptionLabel

    /** The cover gives way to a long name, so that the buttons stay on the screen. */
    readonly property int coverSize: Math.max(200, Math.min(root.height * 0.43, root.width, root.height - titleLabel.height - lines.height))

    implicitWidth: Math.round(root.height / 2)

    Column {
        id: column
        width: root.width

        ArtworkImage {
            objectName: "aboutCover"
            width: root.coverSize
            height: root.coverSize
            whole: true
            source: root.coverUrl
            icon: root.icon
        }

        TypeText {
            id: titleLabel
            width: parent.width
            topPadding: Theme.space.sm
            text: root.title
            typeRole: Theme.text.titleLg
            wrapMode: Text.Wrap
            maximumLineCount: 3
            Accessible.role: Accessible.Heading
            Accessible.name: root.title
        }

        Column {
            id: lines
            width: parent.width
        }
    }

    TypeText {
        id: descriptionLabel
        readonly property int room: Math.floor((root.height - y) / descriptionLabel.lineHeight)
        y: column.height + Theme.space.sm
        width: root.width
        visible: text.length > 0 && descriptionLabel.room >= 2
        text: root.description
        typeRole: Theme.text.bodySm
        color: Theme.color.mutedForeground
        wrapMode: Text.Wrap
        maximumLineCount: Math.max(1, descriptionLabel.room)
    }
}
