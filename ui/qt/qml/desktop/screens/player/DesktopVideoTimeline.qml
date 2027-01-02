import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Typography

/**
 * The player's timeline: played and buffered ranges, chapter marks, and a preview of the frame,
 * time and chapter under the pointer or the dragged handle. A drag seeks when it ends.
 */
Item {
    id: root
    property real position: 0
    property real duration: 0
    property real bufferedUntil: 0
    /** Chapters as `{ start, end, title }` in title time. */
    property var chapters: []
    property var preview: ({})
    property var formatTime: function(seconds) { return String(seconds); }

    readonly property alias slider: slider
    readonly property alias previewCard: previewCard
    readonly property alias previewFrame: previewFrame
    readonly property alias previewText: previewLabel
    readonly property alias bufferedBar: bufferedBar
    readonly property alias chapterMarks: chapterMarks
    /** The title time the preview shows, or -1 while the pointer is elsewhere. */
    readonly property real previewTime: {
        if (!root.enabled || root.duration <= 0) return -1;
        if (slider.pressed) return slider.control.value;
        return hover.hovered ? root.timeAt(hover.point.position.x) : -1;
    }

    signal seekRequested(real position)

    implicitHeight: 24

    // The handle's centre travels this span, so a time maps to the point a click seeks to.
    readonly property real spanStart: slider.control.leftPadding + slider.control.handle.width / 2
    readonly property real spanWidth: Math.max(1, slider.control.availableWidth - slider.control.handle.width)

    function timeAt(x) {
        return Math.max(0, Math.min(1, (x - root.spanStart) / root.spanWidth)) * root.duration;
    }

    function xAt(time) {
        return root.spanStart + (root.duration > 0
            ? Math.max(0, Math.min(1, time / root.duration)) : 0) * root.spanWidth;
    }

    function chapterAt(time) {
        for (let i = 0; i < root.chapters.length; ++i) {
            if (time >= root.chapters[i].start && time < root.chapters[i].end) return root.chapters[i];
        }
        return null;
    }

    HoverHandler {
        id: hover
    }

    DesktopSlider {
        id: slider
        accessibleName: "Position"
        valueText: root.formatTime(slider.value) + " of " + root.formatTime(root.duration)
        anchors.fill: parent
        from: 0
        to: root.duration > 0 ? root.duration : 1
        value: Math.max(0, Math.min(slider.to, root.position))
        stepSize: 1
        enabled: root.enabled && root.duration > 0
        onCommitted: function(value) { if (!slider.canceled) root.seekRequested(value); }

        Rectangle {
            id: bufferedBar
            // Between the track and the handle, and after the played range that covers the start. It is as thin as the track, since
            // the thickness tells what is played.
            parent: slider.control.background
            anchors.verticalCenter: parent.verticalCenter
            x: slider.control.visualPosition * parent.width
            width: Math.max(0, root.xAt(root.bufferedUntil) - slider.control.leftPadding - x)
            height: slider.groove.height
            radius: slider.groove.radius
            visible: root.bufferedUntil > 0
            color: DesktopTheme.color.mutedForeground
            opacity: 0.5
        }
    }

    Repeater {
        id: chapterMarks
        model: root.duration > 0 ? root.chapters.filter(function(chapter) {
            return chapter.start > 0 && chapter.start < root.duration;
        }) : []

        Rectangle {
            required property var modelData
            objectName: "desktopPlayerChapterMark"
            x: Math.round(root.xAt(modelData.start) - width / 2)
            anchors.verticalCenter: parent.verticalCenter
            width: 2
            height: 10
            color: DesktopTheme.color.foreground
        }
    }

    Rectangle {
        id: previewCard
        objectName: "desktopPlayerTimelinePreview"
        readonly property int padding: DesktopTheme.space.sm
        visible: root.previewTime >= 0
        x: Math.round(Math.max(0, Math.min(root.width - width, root.xAt(root.previewTime) - width / 2)))
        y: -height
        z: 10
        width: previewColumn.width + 2 * padding
        height: previewColumn.height + 2 * padding
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: previewColumn
            x: previewCard.padding
            y: previewCard.padding
            width: Math.max(previewFrame.visible ? previewFrame.width : 0, previewLabel.width)

            DesktopPreviewFrame {
                id: previewFrame
                objectName: "desktopPlayerTimelineFrame"
                anchors.horizontalCenter: parent.horizontalCenter
                visible: ready
                width: Number(root.preview.width || 0)
                height: Number(root.preview.height || 0)
                preview: root.preview
                time: Math.max(0, root.previewTime)
            }

            DesktopText {
                id: previewLabel
                objectName: "desktopPlayerTimelineTime"
                readonly property var chapter: root.chapterAt(root.previewTime)
                anchors.horizontalCenter: parent.horizontalCenter
                width: Math.min(implicitWidth, 320)
                text: root.formatTime(Math.max(0, root.previewTime))
                    + (chapter !== null && chapter.title ? " · " + Typography.isolated(chapter.title) : "")
                typeRole: DesktopTheme.text.timecode
                color: DesktopTheme.color.popoverForeground
                horizontalAlignment: Text.AlignHCenter
            }
        }
    }
}
