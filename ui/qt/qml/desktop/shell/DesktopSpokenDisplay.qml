import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The display of a book or an episode: its title, the chapter with the author or the show, and a slider over the chapter.
 * The time in the whole item stands beside the slider, or at the end of the line above where that has no room.
 * While the server gets the file of an episode, it says how far that is, or why the file did not come.
 */
RowLayout {
    id: root
    /** The bar's DesktopPlaybackState. */
    required property var playback
    /** There is a queue of songs behind the item. */
    property bool canReturnToMusic: false
    /** `getting` of the client core's `spoken`: the episode whose file the server gets. Null without one. */
    property var getting: null
    readonly property bool failed: root.getting !== null && root.getting.failed === true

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
    signal tryAgainRequested()
    signal cancelRequested()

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
                id: subtitle
                objectName: "spokenSubtitle"
                Layout.fillWidth: true
                // The player may still have the error of what played before.
                readonly property string problem: root.getting === null ? root.playback.errorText : root.failed ? root.getting.message : ""
                text: problem.length > 0 ? problem
                    : [root.playback.chapter, root.playback.artist].filter(part => part.length > 0).join(" · ")
                typeRole: DesktopTheme.text.caption
                color: problem.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                fit: root.failed ? "wrap" : "elide"
                maxLines: root.failed ? 2 : 1

                HoverHandler { id: pointer }

                // A narrow bar has no room for a long sentence.
                DesktopTooltip {
                    objectName: "spokenSubtitleTooltip"
                    shown: pointer.hovered && root.failed && subtitle.truncated
                    text: subtitle.text
                }
            }

            Time {
                objectName: "spokenTimeAbove"
                typeRole: DesktopTheme.text.monoSm
                visible: root.hasChapters && !root.wide
                text: root.playback.formatTime(root.chapterStart + root.offset)
            }
        }

        DesktopText {
            objectName: "spokenGetting"
            Layout.fillWidth: true
            Layout.preferredHeight: 18
            visible: root.getting !== null && !root.failed
            text: root.getting !== null ? root.getting.text : ""
            typeRole: DesktopTheme.text.caption
            horizontalAlignment: Text.AlignHCenter
        }

        RowLayout {
            visible: root.getting === null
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

    // Without the percentage, which would have it spoken again and again.
    DesktopAnnouncement {
        item: lines
        text: root.getting !== null ? root.getting.message : ""
        urgent: root.failed
    }

    DesktopButton {
        objectName: "spokenTryAgain"
        visible: root.failed
        Layout.alignment: Qt.AlignVCenter
        text: "Try again"
        size: "sm"
        variant: "outline"
        onClicked: root.tryAgainRequested()
    }

    DesktopButton {
        objectName: "spokenStopGetting"
        visible: root.getting !== null && !root.failed
        Layout.alignment: Qt.AlignVCenter
        text: "Cancel"
        size: "sm"
        variant: "ghost"
        onClicked: root.cancelRequested()
    }

    DesktopIconButton {
        objectName: "spokenDismiss"
        visible: root.failed
        Layout.alignment: Qt.AlignVCenter
        iconName: "close"
        tooltip: "Dismiss"
        size: "iconSm"
        variant: "ghost"
        onClicked: root.cancelRequested()
    }

    DesktopIconButton {
        objectName: "spokenBackToMusic"
        // The music is there again once the wait has ended.
        visible: root.canReturnToMusic && root.getting === null
        Layout.alignment: Qt.AlignVCenter
        iconName: "list-music"
        tooltip: "Back to music"
        size: "icon"
        variant: "ghost"
        onClicked: root.musicRequested()
    }
}
