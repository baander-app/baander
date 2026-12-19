import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Subtitle preference default (`video.subtitle_language`) with source/off/language modes. */
Column {
    id: root

    property var store: null
    property var languageEntry: {
        if (!root.store) return null
        root.store.settingsRevision
        return root.store.entryFor("video.subtitle_language")
    }
    property string mode: "source"
    property string draft: ""
    property bool dirty: false
    property bool saving: false
    property bool syncing: false
    property string localError: ""

    readonly property bool loading: root.store ? root.store.settingsLoading : false
    readonly property bool loaded: root.store ? root.store.settingsLoaded : false
    readonly property bool available: root.languageEntry !== null
    readonly property bool hasChoice: root.languageEntry !== null
        && root.languageEntry.choice !== null && root.languageEntry.choice !== undefined
    readonly property bool busy: root.saving || root.loading
    readonly property string loadError: root.store ? root.store.settingsError : ""
    readonly property bool showLoadError: !root.loading && !root.available && (root.loadError.length > 0 || root.loaded)
    readonly property var modeOptions: [
        { label: "Follow video default", value: "source" },
        { label: "Off", value: "off" },
        { label: "Preferred language", value: "language" }
    ]

    readonly property alias languageModeCombo: modeCombo
    readonly property alias languageField: languageField
    readonly property alias saveButton: saveButton
    readonly property alias resetButton: resetButton
    readonly property alias retryButton: retryButton
    readonly property alias errorLabel: errorLabel

    spacing: 4

    function syncLanguage() {
        root.syncing = true
        const entry = root.languageEntry
        const value = entry ? String(entry.value !== undefined && entry.value !== null ? entry.value : "source") : "source"
        if (value === "source" || value === "off") {
            root.mode = value
            root.draft = mode === "language" ? (root.draft.length > 0 ? root.draft : "en") : "en"
        } else {
            root.mode = "language"
            root.draft = value
        }
        modeCombo.value = root.mode
        languageField.text = root.draft
        root.dirty = false
        root.syncing = false
    }

    function selectMode(value) {
        if (root.busy) return
        root.mode = value
        if (value === "language" && (root.draft.length === 0 || root.draft === "off" || root.draft === "source")) {
            root.draft = "en"
            languageField.text = root.draft
        }
        root.dirty = true
        root.localError = ""
        modeCombo.value = root.mode
    }

    function saveLanguage() {
        if (!root.store || root.busy) return
        let value = root.mode
        if (root.mode === "language") {
            value = String(languageField.text).trim()
            if (value.length === 0 || value.length > 63) {
                root.localError = "Use a language tag such as en or en-GB."
                return
            }
        }
        root.localError = ""
        root.saving = true
        root.store.saveSetting("video.subtitle_language", value, function(ok, message) {
            root.saving = false
            if (!ok) {
                root.localError = message
                return
            }
            root.syncLanguage()
        })
    }

    function resetLanguage() {
        if (!root.store || root.busy) return
        root.localError = ""
        root.saving = true
        root.store.resetSetting("video.subtitle_language", function(ok, message) {
            root.saving = false
            if (!ok) {
                root.localError = message
                return
            }
            root.syncLanguage()
        })
    }

    function retry() {
        root.localError = ""
        if (root.store) root.store.loadSettings()
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onSettingsChanged() { root.syncLanguage() }
    }

    Component.onCompleted: root.syncLanguage()

    Rectangle {
        width: root.width
        implicitHeight: content.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: content
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 8

            DesktopText {
                width: parent.width
                text: "Subtitle preference"
                typeRole: DesktopTheme.text.body
                font.weight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Follow the video default, turn subtitles off, or choose a preferred language. Your saved choice for a series takes precedence."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopComboBox {
                id: modeCombo
                objectName: "settingsSubtitleMode"
                width: Math.min(320, parent.width)
                options: root.modeOptions
                value: root.mode
                enabled: !root.busy && root.available
                onOptionSelected: function(value) { root.selectMode(value) }
            }

            DesktopText {
                visible: root.mode === "language"
                text: "Subtitle language"
                typeRole: DesktopTheme.text.caption
                font.weight: 500
                color: DesktopTheme.color.mutedForeground
            }

            DesktopTextField {
                id: languageField
                objectName: "settingsSubtitleLanguage"
                visible: root.mode === "language"
                width: Math.min(260, parent.width)
                placeholderText: "en or en-GB"
                maximumLength: 63
                enabled: !root.busy && root.available
                onAccepted: root.saveLanguage()
            }

            Connections {
                target: languageField.input
                function onTextChanged() {
                    if (!root.syncing) { root.dirty = true; root.localError = "" }
                }
            }

            Row {
                spacing: 8

                DesktopButton {
                    id: saveButton
                    objectName: "settingsSubtitleSave"
                    text: "Save"
                    size: "sm"
                    variant: "primary"
                    enabled: !root.busy && root.available && root.dirty
                    onClicked: root.saveLanguage()
                }

                DesktopButton {
                    id: resetButton
                    objectName: "settingsSubtitleReset"
                    visible: root.hasChoice
                    text: "Reset to source default"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.busy && root.available
                    onClicked: root.resetLanguage()
                }

                DesktopButton {
                    id: retryButton
                    objectName: "settingsSubtitleRetry"
                    visible: !root.loading && !root.available && root.loadError.length > 0
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.retry()
                }
            }

            DesktopText {
                id: errorLabel
                objectName: "settingsSubtitleError"
                width: parent.width
                visible: root.localError.length > 0 || root.showLoadError
                text: root.localError.length > 0 ? root.localError
                    : (root.showLoadError ? "Unable to load subtitle defaults." : "")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }
}
