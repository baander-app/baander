import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One boolean keyed user setting: switch, reset to default and retry when the setting cannot be read or saved.
 */
Rectangle {
    id: root

    property var store: null
    property string settingKey: ""
    property string label: ""
    property string description: ""
    property string failureLabel: "setting"
    property bool defaultValue: false

    property bool checked: false
    property bool hasEntry: false
    property bool hasChoice: false
    property bool busy: false
    property string errorMessage: ""

    readonly property bool unavailable: !root.hasEntry && (!root.store
        || root.store.settingsLoaded || root.store.settingsError.length > 0)
    readonly property bool showRetry: root.unavailable || (root.store && root.store.settingsError.length > 0 && !root.hasEntry)

    readonly property alias switchItem: toggle
    readonly property alias resetButton: resetButton
    readonly property alias retryButton: retryButton
    readonly property alias errorLabel: errorLabel
    readonly property alias titleLabel: titleLabel
    readonly property alias descriptionLabel: descriptionLabel

    signal changed()

    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1
    radius: DesktopTheme.radius.lg
    implicitWidth: 320
    implicitHeight: content.implicitHeight + 32

    function entry() {
        return root.store ? root.store.entryFor(root.settingKey) : null
    }

    function sync() {
        const current = root.entry()
        root.hasEntry = current !== null
        if (current) {
            root.checked = current.value === true
            root.hasChoice = current.choice !== null && current.choice !== undefined
        } else {
            root.checked = root.defaultValue
            root.hasChoice = false
        }
    }

    function requestToggle(value) {
        if (root.busy || root.unavailable || !root.store) {
            root.sync()
            return
        }
        const previous = root.checked
        root.checked = value
        root.busy = true
        root.errorMessage = ""
        root.store.saveSetting(root.settingKey, value, function(ok, message) {
            root.busy = false
            if (!ok) {
                root.checked = previous
                root.errorMessage = "Unable to save your " + root.failureLabel + " preference. Try again."
            } else {
                root.sync()
            }
            root.changed()
        })
    }

    function resetToDefault() {
        if (root.busy || !root.store) return
        root.busy = true
        root.errorMessage = ""
        root.store.resetSetting(root.settingKey, function(ok, message) {
            root.busy = false
            if (!ok) root.errorMessage = "Unable to reset your " + root.failureLabel + " preference. Try again."
            else root.sync()
            root.changed()
        })
    }

    function retry() {
        root.errorMessage = ""
        if (root.store) root.store.loadSettings()
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onSettingsChanged() { root.sync() }
    }

    Component.onCompleted: root.sync()

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 8

        Row {
            width: parent.width
            spacing: 12

            Column {
                width: Math.max(0, parent.width - toggle.width - 12)
                spacing: 4

                DesktopText {
                    id: titleLabel
                    objectName: "settingsToggleLabel-" + root.settingKey
                    width: parent.width
                    text: root.label
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    id: descriptionLabel
                    width: parent.width
                    visible: root.description.length > 0
                    text: root.description
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopSwitch {
                id: toggle
                objectName: "settingsSwitch-" + root.settingKey
                accessibleName: titleLabel.text
                enabled: !root.busy && !root.unavailable
                checked: root.checked
                onToggled: function(value) { root.requestToggle(value) }
            }
        }

        Row {
            visible: root.hasChoice || root.unavailable || root.errorMessage.length > 0
            spacing: 8

            DesktopButton {
                id: resetButton
                objectName: "settingsReset-" + root.settingKey
                visible: root.hasChoice
                text: "Reset to default"
                variant: "ghost"
                size: "sm"
                enabled: !root.busy
                onClicked: root.resetToDefault()
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsRetry-" + root.settingKey
                visible: root.showRetry
                text: "Retry"
                variant: "ghost"
                size: "sm"
                onClicked: root.retry()
            }
        }

        DesktopText {
            id: errorLabel
            objectName: "settingsError-" + root.settingKey
            width: parent.width
            visible: root.errorMessage.length > 0 || (root.showRetry && root.unavailable)
            text: root.errorMessage.length > 0 ? root.errorMessage
                : ("Unable to load your " + root.failureLabel + " preference.")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
