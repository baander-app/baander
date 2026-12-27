import QtQuick
import QtQuick.Effects
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What the player shows while it waits for a frame: a start covers the picture, a wait at a known
 * position shows a blurred preview of it, and after a while a spinner and a line name what the
 * wait is for. It takes no input, so the controls above it stay usable.
 */
Item {
    id: root
    /** The engine's `waiting` map; empty when nothing holds the picture. */
    property var waiting: ({})
    property var preview: ({})
    property var formatTime: function(seconds) { return String(seconds); }
    /** What the controls cover of the picture, so that the card stands between them. */
    property real topInset: 0
    property real bottomInset: 0

    readonly property int spinnerDelayMs: 500
    readonly property int lineDelayMs: 3000
    readonly property int longDelayMs: 30000
    readonly property string cause: String(root.waiting.cause || "")
    readonly property real target: root.waiting.target !== undefined ? Number(root.waiting.target) : 0
    readonly property alias progressCard: progressCard
    readonly property alias previewFrame: previewFrame
    readonly property alias lineText: lineLabel
    readonly property string line: {
        if (root.elapsedMs < root.lineDelayMs) return "";
        if (root.elapsedMs >= root.longDelayMs) return "This is taking longer than usual…";
        const at = root.target > 0 ? root.formatTime(root.target) : "";
        const starting = at ? "Starting the video at " + at + "…" : "Starting the video…";
        const producing = at ? "Preparing the video from " + at + "…" : "Preparing the video…";
        switch (String(root.waiting.stage || "")) {
        case "awaiting_video_slot": return "Waiting for a free video slot…";
        case "preparing_subtitles": return "Preparing subtitles…";
        case "starting": return starting;
        case "producing": return producing;
        }
        switch (root.cause) {
        case "start": return starting;
        case "skip": return producing;
        case "change": return root.waiting.change === "subtitles" ? "Preparing subtitles…"
            : root.waiting.change === "audio" ? "Switching the audio track…" : "Switching quality…";
        default: return "Waiting for the server…";
        }
    }
    /** How long the wait had lasted when it last passed one of the delays. */
    property real elapsedMs: 0

    visible: root.cause.length > 0

    onWaitingChanged: root.readClock()
    Component.onCompleted: root.readClock()

    function readClock() {
        stepTimer.stop();
        // Bindings on `waiting`, such as `cause`, may still hold the previous wait here.
        if (!root.waiting.cause) {
            root.elapsedMs = 0;
            return;
        }
        root.elapsedMs = Math.max(0, Date.now() - Number(root.waiting.startedAt || Date.now()));
        const next = [root.spinnerDelayMs, root.lineDelayMs, root.longDelayMs]
            .find(function(step) { return step > root.elapsedMs; });
        if (next === undefined) return;
        stepTimer.interval = Math.ceil(next - root.elapsedMs);
        stepTimer.start();
    }

    Timer {
        id: stepTimer
        onTriggered: root.readClock()
    }

    Rectangle {
        anchors.fill: parent
        visible: root.cause === "start"
        color: DesktopTheme.color.background
    }

    DesktopPreviewFrame {
        id: previewFrame
        readonly property real cellRatio: Number(root.preview.width || 16) / Number(root.preview.height || 9)
        anchors.centerIn: parent
        width: Math.min(root.width, root.height * cellRatio)
        height: width / cellRatio
        visible: ready && (root.cause === "skip" || (root.cause === "start" && root.target > 0))
        preview: root.preview
        time: root.target
        layer.enabled: visible
        layer.effect: MultiEffect {
            blurEnabled: true
            blurMax: 32
            blur: 0.5
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
        opacity: 0.4
    }

    Rectangle {
        id: progressCard
        objectName: "desktopPlayerWaiting"
        anchors.centerIn: parent
        anchors.verticalCenterOffset: Math.round((root.topInset - root.bottomInset) / 2)
        width: progressColumn.width + 2 * DesktopTheme.space.lg
        height: progressColumn.height + 2 * DesktopTheme.space.lg
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        visible: root.elapsedMs >= root.spinnerDelayMs

        Column {
            id: progressColumn
            anchors.centerIn: parent
            spacing: DesktopTheme.space.md

            DesktopSpinner {
                anchors.horizontalCenter: parent.horizontalCenter
                width: 32
                height: 32
                color: DesktopTheme.color.foreground
                running: progressCard.visible
            }

            DesktopText {
                id: lineLabel
                objectName: "desktopPlayerWaitingLine"
                anchors.horizontalCenter: parent.horizontalCenter
                width: Math.min(implicitWidth, 464, root.width - 4 * DesktopTheme.space.lg)
                fit: "wrap"
                visible: text.length > 0
                text: root.line
                typeRole: DesktopTheme.text.body
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter

                DesktopAnnouncement { item: lineLabel; text: lineLabel.text; urgent: false }
            }
        }
    }
}
