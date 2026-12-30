import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Audio settings: volume normalisation, loudness target, crossfade and the speed of books, plus the link to the equalizer page.
 */
Column {
    id: root

    property var store: null
    property bool saving: false
    property bool customMode: false
    property string customDraft: ""
    property string selectedTargetKey: "-14"
    property string localError: ""

    readonly property var payload: root.store ? root.store.audioPayload : ({})
    readonly property bool loading: root.store ? root.store.audioLoading : false
    readonly property bool loaded: root.store ? root.store.audioLoaded : false
    readonly property string loadError: root.store ? root.store.audioError : ""
    readonly property bool normalizationEnabled: root.payload && root.payload.normalizationEnabled === true
    readonly property real targetLufs: root.payload && typeof root.payload.targetLufs === "number"
        ? root.payload.targetLufs : -14
    readonly property bool busy: root.saving || root.loading
    /** A custom target is chosen or typed that has not been saved. */
    readonly property bool editing: root.customMode
        && (customField.text !== root.customDraft || root.presetValueFor(root.targetLufs) !== "custom")
    readonly property bool controlsEnabled: !root.busy && root.loaded && root.loadError.length === 0
    readonly property var loudnessOptions: [
        { label: "Quiet (−23 LUFS)", value: "-23" },
        { label: "Relaxed (−18 LUFS)", value: "-18" },
        { label: "Balanced (−16 LUFS)", value: "-16" },
        { label: "Louder (−14 LUFS)", value: "-14" },
        { label: "Custom", value: "custom" }
    ]

    readonly property alias normalizationSwitch: normalizationSwitch
    readonly property alias loudnessCombo: loudnessCombo
    readonly property alias customField: customField
    readonly property alias saveCustomButton: saveCustomButton
    readonly property alias crossfade: crossfade
    readonly property alias speechSpeed: speechSpeed
    readonly property alias equalizerButton: equalizerButton
    readonly property alias retryButton: retryButton
    readonly property alias errorLabel: errorLabel

    signal equalizerRequested()

    spacing: 12

    function presetValueFor(target) {
        const presets = [-23, -18, -16, -14]
        for (let i = 0; i < presets.length; ++i) {
            if (Math.abs(presets[i] - Number(target)) < 0.001) return String(presets[i])
        }
        return "custom"
    }

    function syncTarget() {
        const key = root.presetValueFor(root.targetLufs)
        root.selectedTargetKey = key
        root.customMode = key === "custom"
        root.customDraft = String(root.targetLufs)
        if (loudnessCombo) loudnessCombo.value = root.selectedTargetKey
        if (customField) customField.text = root.customDraft
    }

    function refreshLocalError() {
        root.localError = root.loadError.length > 0 ? root.loadError : ""
    }

    function setNormalization(value) {
        if (!root.store || root.busy) {
            normalizationSwitch.checked = root.normalizationEnabled
            return
        }
        root.localError = ""
        root.saving = true
        root.store.saveAudioPreferences({ normalizationEnabled: value === true }, function(ok, message) {
            root.saving = false
            if (!ok) root.localError = message
            else root.syncTarget()
            normalizationSwitch.checked = root.normalizationEnabled
        })
    }

    function setTargetLufs(value) {
        if (!root.store || root.busy) {
            root.syncTarget()
            return
        }
        const numeric = Number(value)
        if (!isFinite(numeric)) {
            root.localError = "Enter a finite number in LUFS."
            return
        }
        root.localError = ""
        root.saving = true
        root.store.saveAudioPreferences({ targetLufs: numeric }, function(ok, message) {
            root.saving = false
            if (!ok) root.localError = message
            root.refreshLocalError()
            root.syncTarget()
            if (!ok) {
                loudnessCombo.value = root.selectedTargetKey
            }
        })
    }

    function commitCustomTarget() {
        const text = String(customField.text).trim()
        const numeric = Number(text)
        if (text.length === 0 || !isFinite(numeric)) {
            root.localError = "Enter a finite number in LUFS."
            return
        }
        root.setTargetLufs(numeric)
    }

    function retry() {
        root.localError = ""
        if (root.store) root.store.loadAudioPreferences()
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onAudioAnswered() {
            root.refreshLocalError()
            if (root.store.audioLoaded) root.syncTarget()
            else normalizationSwitch.checked = root.normalizationEnabled
        }
    }

    Component.onCompleted: {
        root.refreshLocalError()
        root.syncTarget()
    }

    // Volume normalization
    Rectangle {
        width: parent.width
        implicitHeight: normContent.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Row {
            id: normContent
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 12

            Column {
                width: Math.max(0, parent.width - normalizationSwitch.width - 12)
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Volume Normalization"
                    heading: true
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    text: "Automatically adjust volume to maintain consistent loudness"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopSwitch {
                id: normalizationSwitch
                objectName: "settingsNormalizationSwitch"
                accessibleName: "Volume normalization"
                enabled: root.controlsEnabled
                onToggled: function(value) { root.setNormalization(value) }
            }
        }
    }

    Binding {
        target: normalizationSwitch
        property: "checked"
        value: root.normalizationEnabled
        when: !root.saving
        restoreMode: Binding.RestoreBindingOrValue
    }

    // Loudness target
    Rectangle {
        width: parent.width
        implicitHeight: targetColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: targetColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Loudness target"
                heading: true
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopComboBox {
                id: loudnessCombo
                objectName: "settingsLoudnessTarget"
                accessibleName: "Loudness target"
                width: Math.min(320, parent.width)
                options: root.loudnessOptions
                value: root.selectedTargetKey
                enabled: root.controlsEnabled && root.normalizationEnabled
                onOptionSelected: function(value) {
                    if (value === "custom") {
                        root.customMode = true
                        root.customDraft = String(root.targetLufs)
                        customField.text = root.customDraft
                    } else {
                        root.customMode = false
                        root.setTargetLufs(Number(value))
                    }
                }
            }

            Row {
                visible: root.customMode
                width: parent.width
                spacing: 8

                DesktopTextField {
                    id: customField
                    objectName: "settingsCustomLoudness"
                    width: Math.min(200, Math.max(120, parent.width - saveCustomButton.width - 8))
                    placeholderText: "Target in LUFS"
                    enabled: root.controlsEnabled && root.normalizationEnabled
                    onAccepted: root.commitCustomTarget()
                }

                DesktopButton {
                    id: saveCustomButton
                    objectName: "settingsCustomLoudnessSave"
                    text: "Save target"
                    size: "sm"
                    variant: "secondary"
                    enabled: root.controlsEnabled && root.normalizationEnabled
                    onClicked: root.commitCustomTarget()
                }
            }

            DesktopText {
                width: parent.width
                text: "Playback gain limits still apply, so some recordings may not reach this target."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }

    SettingsCrossfade {
        id: crossfade
        objectName: "settingsCrossfade"
        width: parent.width
        store: root.store
    }

    SettingsSpeechSpeed {
        id: speechSpeed
        objectName: "settingsSpeechSpeedCard"
        width: parent.width
        store: root.store
    }

    // Equalizer link
    Rectangle {
        width: parent.width
        implicitHeight: eqContent.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Row {
            id: eqContent
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 12

            Column {
                width: Math.max(0, parent.width - equalizerButton.width - 12)
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Equalizer"
                    heading: true
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Configure EQ bands, presets, and visualizer"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopButton {
                id: equalizerButton
                objectName: "settingsOpenEqualizer"
                text: "Open EQ"
                size: "sm"
                variant: "outline"
                onClicked: root.equalizerRequested()
            }
        }
    }

    Row {
        visible: root.localError.length > 0 || root.loading
        spacing: 8

        DesktopErrorText {
            id: errorLabel
            objectName: "settingsAudioError"
            width: Math.max(100, root.width - retryButton.width - 8)
            text: root.loading ? "Loading audio preferences…" : root.localError
            typeRole: DesktopTheme.text.caption
            failed: !root.loading
        }

        DesktopButton {
            id: retryButton
            objectName: "settingsAudioRetry"
            visible: !root.loading && root.loadError.length > 0
            text: "Retry"
            variant: "ghost"
            size: "sm"
            onClicked: root.retry()
        }
    }
}
