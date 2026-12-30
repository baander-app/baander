import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The display of a book or an episode: its title, the chapter with the author or the show, and a slider over the chapter.
 * The time in the whole item stands beside the slider, or at the end of the line above where that has no room.
 */
RowLayout {
    id: root
    /** The bar's DesktopPlaybackState. */
    required property var playback
    /** There is a queue of songs behind the item. */
    property bool canReturnToMusic: false

    readonly property alias slider: slider
    readonly property bool hasChapters: root.playback.chapter.length > 0
    readonly property bool wide: lines.width >= DesktopTheme.scaled(370)
    /** The slider keeps the chapter in which it was taken. */
    property real chapterStart: 0
    property real chapterLength: 0
    /** The time in the chapter. */
    readonly property real offset: slider.pressed ? slider.control.value
        : Math.max(0, Math.min(root.chapterLength, root.playback.position - root.chapterStart))
    /** The same as the slider shows it: it follows once a pixel is reached, because each change has the window drawn again. */
    property real shownOffset: 0
    readonly property string status: root.playback.preparing ? "Preparing…" : root.playback.recovering ? "Reconnecting…" : ""

    signal musicRequested()

    spacing: 16

    function follow() {
        if (!root.enabled || slider.pressed) return
        const pixel = root.chapterLength / Math.max(1, slider.width * Screen.devicePixelRatio)
        if (slider.control.activeFocus || Math.abs(root.offset - root.shownOffset) >= pixel) root.shownOffset = root.offset
    }

    onOffsetChanged: root.follow()
    onEnabledChanged: root.follow()
    Component.onCompleted: root.follow()

    Binding on chapterStart {
        when: !slider.pressed
        value: root.playback.chapterStart
        restoreMode: Binding.RestoreNone
    }

    Binding on chapterLength {
        when: !slider.pressed
        value: root.playback.chapterLength
        restoreMode: Binding.RestoreNone
    }

    component Time: DesktopText {
        typeRole: DesktopTheme.text.timecode
        color: DesktopTheme.color.mutedForeground
    }

    ColumnLayout {
        id: lines
        Layout.fillWidth: true
        Layout.alignment: Qt.AlignVCenter
        spacing: 0

        DesktopText {
            objectName: "spokenTitle"
            Layout.fillWidth: true
            text: root.playback.title
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            horizontalAlignment: Text.AlignHCenter
            elide: Text.ElideRight
        }

        RowLayout {
            Layout.fillWidth: true
            spacing: 12

            DesktopText {
                objectName: "spokenSubtitle"
                Layout.fillWidth: true
                readonly property bool failed: root.playback.errorText.length > 0
                text: failed ? root.playback.errorText
                    : [root.playback.chapter, root.playback.artist].filter(part => part.length > 0).join(" · ")
                typeRole: DesktopTheme.text.caption
                color: failed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                elide: Text.ElideRight
            }

            Time {
                objectName: "spokenTimeAbove"
                typeRole: DesktopTheme.text.monoSm
                visible: root.hasChapters && !root.wide
                text: root.playback.formatTime(root.chapterStart + root.offset)
            }
        }

        RowLayout {
            Layout.fillWidth: true
            Layout.preferredHeight: 18
            spacing: 12

            Time {
                objectName: "spokenPosition"
                Layout.preferredWidth: root.status.length > 0 ? implicitWidth : Math.max(implicitWidth, DesktopTheme.scaled(42))
                text: root.status.length > 0 ? root.status : root.playback.formatTime(root.offset)
                horizontalAlignment: Text.AlignRight
            }

            DesktopSlider {
                id: slider
                objectName: "spokenProgress"
                accessibleName: root.hasChapters ? "Position in the chapter" : "Position"
                valueText: root.playback.formatTime(root.offset) + " of " + root.playback.formatTime(root.chapterLength)
                Layout.fillWidth: true
                Layout.preferredHeight: 18
                from: 0
                to: Math.max(1, root.chapterLength)
                value: root.shownOffset
                stepSize: 1
                enabled: root.playback.duration > 0
                onCommitted: value => { if (!slider.canceled) root.playback.seekTo(root.chapterStart + value) }
            }

            Time {
                objectName: "spokenLength"
                Layout.preferredWidth: Math.max(implicitWidth, DesktopTheme.scaled(42))
                text: root.playback.formatTime(root.chapterLength)
            }

            Time {
                objectName: "spokenTimeBeside"
                typeRole: DesktopTheme.text.monoSm
                visible: root.hasChapters && root.wide
                text: root.playback.formatTime(root.chapterStart + root.offset) + " / " + root.playback.formatTime(root.playback.duration)
            }
        }
    }

    DesktopIconButton {
        objectName: "spokenBackToMusic"
        visible: root.canReturnToMusic
        Layout.alignment: Qt.AlignVCenter
        iconName: "list-music"
        tooltip: "Back to music"
        size: "icon"
        variant: "ghost"
        onClicked: root.musicRequested()
    }
}
