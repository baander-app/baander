import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The chapter list of the player: the current chapter is marked, choosing one seeks to its start. */
Column {
    id: root
    property var chapters: []
    property real position: 0
    /** The state of the title's playback information: loading, ready or failed. */
    property string informationState: ""
    property var formatTime: function(seconds) { return String(seconds); }

    readonly property int currentIndex: root.chapters.findIndex(function(chapter) {
        return root.position >= chapter.start && root.position < chapter.end;
    })
    readonly property alias chapterButtons: chapterButtons
    readonly property alias emptyText: emptyLabel

    signal chapterChosen(real start)

    spacing: 2

    ArrowGroup {}

    Repeater {
        id: chapterButtons
        model: root.chapters

        DesktopButton {
            required property var modelData
            required property int index
            width: root.width
            alignment: Text.AlignLeft
            text: root.formatTime(modelData.start) + (modelData.title ? " · " + modelData.title : "")
            variant: "ghost"
            twoState: true
            checked: index === root.currentIndex
            onClicked: root.chapterChosen(modelData.start)
        }
    }

    DesktopText {
        id: emptyLabel
        width: root.width
        visible: root.chapters.length === 0 && root.informationState !== "failed"
        text: root.informationState === "loading"
            ? "Loading chapters…" : "No chapters are available for this video."
        typeRole: DesktopTheme.text.body
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }
}
