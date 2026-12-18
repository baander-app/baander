import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "nowPlayingScreen"
    property var playbackQueue: null

    readonly property string title: playbackQueue && playbackQueue.currentTitle && playbackQueue.currentTitle.length > 0
        ? playbackQueue.currentTitle : "Nothing playing"
    readonly property string subtitle: playbackQueue && playbackQueue.currentSubtitle ? playbackQueue.currentSubtitle : ""
    readonly property string sourceTitle: playbackQueue && playbackQueue.sourceTitle ? playbackQueue.sourceTitle : ""
    readonly property int queueCount: playbackQueue && playbackQueue.queue ? playbackQueue.queue.length : 0
    readonly property bool playing: playbackQueue ? playbackQueue.playing === true : false

    property alias titleText: titleLabel
    property alias subtitleText: subtitleLabel
    property alias sourceText: sourceLabel
    property alias queueText: queueLabel

    function focusInitial() {
        root.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        spacing: Theme.space.sm

        TypeText {
            width: parent.width
            text: "Now playing"
            typeRole: Theme.text.label
            color: Theme.color.accentText
            horizontalAlignment: Text.AlignLeft
        }

        TypeText {
            id: titleLabel
            objectName: "nowPlayingTitle"
            width: parent.width
            text: root.title
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        TypeText {
            id: subtitleLabel
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.subtitle
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        TypeText {
            id: sourceLabel
            width: parent.width
            visible: text.length > 0
            text: root.sourceTitle
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        TypeText {
            id: queueLabel
            width: parent.width
            text: root.queueCount === 1 ? "1 track in the queue"
                : root.queueCount + " tracks in the queue"
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
        }
    }
}
