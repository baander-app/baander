import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The player's settings: quality, tracks, their timing and the look of text subtitles. */
Column {
    id: root
    /** The player overlay, which holds the choices and applies them. */
    property var player: null

    readonly property alias qualityCombo: qualityChoice
    readonly property alias audioCombo: audioChoice
    readonly property alias subtitleCombo: subtitleChoice
    readonly property alias subtitleSizeCombo: subtitleSizeChoice
    readonly property alias subtitleBackgroundCombo: subtitleBackgroundChoice
    readonly property alias audioTiming: audioTimingRow
    readonly property alias subtitleTiming: subtitleTimingRow
    readonly property alias deliveryText: deliveryLabel
    readonly property var choices: [qualityChoice, audioChoice, subtitleChoice,
                                    subtitleSizeChoice, subtitleBackgroundChoice]
    readonly property bool hasSubtitles: root.player.subtitleOptions.length > 1
    readonly property bool subtitleOn: root.player.selectedSubtitleKey !== "off"

    signal closeRequested()

    /** Closes an open choice list; false when none is open. */
    function closeChoice() {
        for (const choice of root.choices) {
            if (choice.popup.opened) {
                choice.close();
                return true;
            }
        }
        return false;
    }

    spacing: DesktopTheme.space.md

    component Choice: DesktopComboBox {
        id: choice
        property string current: ""
        signal chosen(string value)
        /** Escape while the list is closed, which a combo box would keep to itself. */
        signal dismissed()

        width: parent ? parent.width : implicitWidth
        opacity: enabled ? 1.0 : 0.5
        value: choice.current
        onOptionSelected: function(value) {
            choice.chosen(value);
            // The list assigned `value` itself; bound again, a refused choice shows what plays.
            choice.value = Qt.binding(function() { return choice.current; });
        }
        Keys.onEscapePressed: {
            if (choice.popup.opened) choice.close();
            else choice.dismissed();
        }
    }

    component Hint: DesktopText {
        width: parent ? parent.width : implicitWidth
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    component Timing: Column {
        id: timing
        property string title: ""
        property int offset: 0
        readonly property int step: 100
        readonly property int limit: 10000
        readonly property alias earlierButton: earlier
        readonly property alias laterButton: later
        readonly property alias resetButton: reset
        readonly property alias valueText: valueLabel
        signal chosen(int offset)

        width: parent ? parent.width : implicitWidth
        spacing: DesktopTheme.space.sm
        opacity: enabled ? 1.0 : 0.5

        DesktopText {
            text: timing.title
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        Row {
            spacing: DesktopTheme.space.sm

            DesktopButton {
                id: earlier
                text: "Earlier"
                Accessible.name: text + ": " + timing.title
                variant: "outline"
                size: "sm"
                enabled: timing.offset > -timing.limit
                onClicked: timing.chosen(Math.max(-timing.limit, timing.offset - timing.step))
            }

            DesktopText {
                id: valueLabel
                anchors.verticalCenter: parent.verticalCenter
                width: DesktopTheme.scaled(96)
                text: (timing.offset > 0 ? "+" : "") + timing.offset + " ms"
                typeRole: DesktopTheme.text.timecode
                color: DesktopTheme.color.popoverForeground
                horizontalAlignment: Text.AlignHCenter
                // The focus stays on the button that has changed it.
                onTextChanged: if (visible) Accessible.announce(text, Accessible.Polite)
            }

            DesktopButton {
                id: later
                text: "Later"
                Accessible.name: text + ": " + timing.title
                variant: "outline"
                size: "sm"
                enabled: timing.offset < timing.limit
                onClicked: timing.chosen(Math.min(timing.limit, timing.offset + timing.step))
            }

            DesktopButton {
                id: reset
                text: "Reset"
                Accessible.name: text + ": " + timing.title
                variant: "ghost"
                size: "sm"
                enabled: timing.offset !== 0
                onClicked: timing.chosen(0)
            }
        }
    }

    Column {
        width: parent.width
        spacing: DesktopTheme.space.sm

        Choice {
            id: qualityChoice
            objectName: "desktopPlayerQuality"
            visible: !root.player.discTitlePlaying && !root.player.localFilePlaying
            enabled: root.player.qualityOptions.length > 1
            label: "Quality"
            options: root.player.qualityOptions
            current: root.player.selectedQualityKey
            onDismissed: root.closeRequested()
            onChosen: function(value) { root.player.chooseQualityKey(value); }
        }

        Hint {
            visible: qualityChoice.visible && !qualityChoice.enabled
            text: "No manual quality is available for this source. Sources with unknown dimensions use Auto."
        }

        DesktopText {
            visible: !qualityChoice.visible && deliveryLabel.visible
            text: "Playback"
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        // How the server sends the film, and what the player makes of it. It changes with each dropped frame, and every change
        // has the window drawn again, also below a closed panel.
        Hint {
            id: deliveryLabel
            objectName: "desktopPlayerDelivery"
            visible: text.length > 0
            text: root.visible ? [root.player.streamModeLabel, root.player.informationLine].filter(part => part.length > 0).join("\n") : ""
        }
    }

    Choice {
        id: audioChoice
        objectName: "desktopPlayerAudioTracks"
        enabled: root.player.audioOptions.length > 0
        label: "Audio track"
        placeholderText: "Default audio"
        options: root.player.audioOptions
        current: root.player.selectedAudioKey
        onDismissed: root.closeRequested()
        onChosen: function(value) { root.player.chooseAudioKey(value); }
    }

    Timing {
        id: audioTimingRow
        objectName: "desktopPlayerAudioTiming"
        enabled: audioChoice.enabled
        title: "Audio timing"
        offset: root.player.audioOffsetMs
        onChosen: function(offset) { root.player.setAudioOffset(offset); }
    }

    Choice {
        id: subtitleChoice
        objectName: "desktopPlayerSubtitleTracks"
        enabled: root.hasSubtitles
        label: "Subtitles"
        options: root.player.subtitleOptions
        current: root.player.selectedSubtitleKey
        onDismissed: root.closeRequested()
        onChosen: function(value) { root.player.chooseSubtitleKey(value); }
    }

    Hint {
        visible: !root.hasSubtitles
        text: "No selectable subtitles are available."
    }

    Choice {
        id: subtitleSizeChoice
        objectName: "desktopPlayerSubtitleSize"
        enabled: root.player.subtitleAppearanceAvailable
        label: "Subtitle size"
        options: [{ value: "small", label: "Small" }, { value: "normal", label: "Normal" },
                  { value: "large", label: "Large" }]
        current: root.player.subtitleSize
        onDismissed: root.closeRequested()
        onChosen: function(value) { root.player.subtitleSize = value; }
    }

    Choice {
        id: subtitleBackgroundChoice
        objectName: "desktopPlayerSubtitleBackground"
        enabled: root.player.subtitleAppearanceAvailable
        label: "Subtitle background"
        options: [{ value: "on", label: "On" }, { value: "off", label: "Off" }]
        current: root.player.subtitleBackground ? "on" : "off"
        onDismissed: root.closeRequested()
        onChosen: function(value) { root.player.subtitleBackground = value === "on"; }
    }

    Timing {
        id: subtitleTimingRow
        objectName: "desktopPlayerSubtitleTiming"
        enabled: root.hasSubtitles && root.subtitleOn
        title: "Subtitle timing"
        offset: root.player.subtitleOffsetMs
        onChosen: function(offset) { root.player.setSubtitleOffset(offset); }
    }

    Hint {
        text: "Steps of 0.1 second, up to 10 seconds each way."
    }

    DesktopShortcutGroup {
        objectName: "desktopPlayerShortcuts"
        width: parent.width
        content: ({ title: "Keyboard", entries: [
            { label: "Play or pause", keys: ["Space", "K"] },
            { label: "Skip 10 seconds", keys: ["Left", "Right"] },
            { label: "Volume", keys: ["Up", "Down"] },
            { label: "Volume, also in a panel", keys: ["Ctrl+Up", "Ctrl+Down"] },
            { label: "Mute", keys: ["M"] },
            { label: "Full screen", keys: ["F", "F11"] },
            { label: "Menu", keys: ["Menu", "Shift+F10"] },
            { label: "Go back one step", keys: ["Esc"] },
            { label: "Close the player", keys: ["Ctrl+W"] }
        ] })
    }
}
