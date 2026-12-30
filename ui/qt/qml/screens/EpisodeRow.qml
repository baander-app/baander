import QtQuick
import Baander.Theme
import Baander.Components

/** An episode in the list of its season: its still with how much of it has been seen, its name, and its length. */
Focusable {
    id: root
    /** The core's episode. */
    property var episode: ({})

    readonly property alias still: still
    readonly property alias progressBar: progressBar
    readonly property string name: root.episode.displayName ?? ""
    /** One without a name of its own is called by its number already. */
    readonly property string line: [root.episode.numberText, root.episode.stateText].filter(part => part && part !== root.name).join(" · ")
    readonly property real progress: root.episode.progress ?? 0

    radius: Theme.radius.md
    grows: false

    Accessible.role: Accessible.Button
    Accessible.name: [root.name, root.line, lengthLabel.text].filter(part => part).join(", ")
    Accessible.onPressAction: root.activated()

    ArtworkImage {
        id: still
        x: Theme.space.sm
        width: 192
        height: 108
        anchors.verticalCenter: parent.verticalCenter
        radius: Theme.radius.sm
        source: root.episode.stillUrl || ""
        standIn: String(root.episode.episodeNumber ?? root.episode.absoluteNumber ?? NameLetters.initialOf(root.name))
    }

    Rectangle {
        id: progressBar
        visible: root.progress > 0 && root.progress < 1
        x: still.x + Theme.space.xs
        y: still.y + still.height - height - Theme.space.xs
        width: still.width - 2 * Theme.space.xs
        height: 6
        radius: height / 2
        color: Theme.color.secondary

        Rectangle {
            width: Math.max(height, Math.round(parent.width * root.progress))
            height: parent.height
            radius: parent.radius
            color: Theme.color.primary
        }
    }

    Column {
        anchors.left: still.right
        anchors.leftMargin: 24
        anchors.right: lengthLabel.visible ? lengthLabel.left : parent.right
        anchors.rightMargin: 24
        anchors.verticalCenter: parent.verticalCenter

        TypeText {
            width: parent.width
            text: root.name
            typeRole: Theme.text.body
        }

        TypeText {
            width: parent.width
            visible: text.length > 0
            text: root.line
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }
    }

    TypeText {
        id: lengthLabel
        /** On a screen of 4:3 the name needs the room. */
        visible: root.width >= 600
        anchors.right: parent.right
        anchors.rightMargin: Theme.space.sm
        anchors.verticalCenter: parent.verticalCenter
        text: root.episode.lengthText ?? ""
        typeRole: Theme.text.monoSm
        color: Theme.color.mutedForeground
    }
}
