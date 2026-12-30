import QtQuick
import Baander.Desktop.Components

/** The buttons of a book or an episode in its details: one that plays it, and those that mark it. */
Flow {
    id: root
    /** The `ListeningActions` of the item. */
    required property var actions
    readonly property alias playButton: playButton
    readonly property alias markRepeater: markRepeater

    width: parent ? parent.width : 0
    spacing: 8

    DesktopButton {
        id: playButton
        objectName: "detailsPlay"
        text: root.actions.playText
        iconName: root.actions.playIcon
        variant: "primary"
        onClicked: root.actions.play()
    }

    Repeater {
        id: markRepeater
        model: root.actions.marks
        delegate: DesktopButton {
            required property var modelData
            objectName: modelData.finished ? "detailsMarkFinished" : "detailsMarkUnfinished"
            text: modelData.label
            variant: "outline"
            enabled: !root.actions.busy
            onClicked: root.actions.mark(modelData.finished)
        }
    }
}
