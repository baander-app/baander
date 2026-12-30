import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** How fast books and episodes play that have no speed of their own. */
Rectangle {
    id: root

    property var store: null

    /** The member's default speed, in percent. */
    readonly property string settingKey: "spoken_audio.speed_percent"
    property var entry: null
    property bool busy: false
    property string errorMessage: ""
    readonly property bool answered: root.store !== null && (root.store.settingsLoaded || root.store.settingsError.length > 0)
    readonly property bool unavailable: root.entry === null && root.answered
    readonly property bool hasChoice: root.entry !== null && root.entry.choice !== null && root.entry.choice !== undefined

    readonly property alias control: control
    readonly property alias resetButton: resetButton
    readonly property alias retryButton: retryButton
    readonly property alias errorLabel: errorLabel

    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1
    radius: DesktopTheme.radius.lg
    implicitWidth: 320
    implicitHeight: content.implicitHeight + 32

    function sync() { root.entry = root.store ? root.store.entryFor(root.settingKey) : null; }

    function write(change) {
        root.busy = true;
        root.errorMessage = "";
        change(ok => {
            root.busy = false;
            root.errorMessage = ok ? "" : "Your change was not saved. Try again.";
        });
    }

    Connections {
        target: root.store
        ignoreUnknownSignals: true
        function onSettingsChanged() { root.sync(); }
    }

    Component.onCompleted: root.sync()

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 12

        Column {
            width: parent.width
            spacing: 4

            DesktopText {
                width: parent.width
                text: "Speed of audiobooks and episodes"
                heading: true
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
                fit: "wrap"
            }

            DesktopText {
                width: parent.width
                text: "How fast they play until you choose another speed for a book or a show."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }

        DesktopSpeedControl {
            id: control
            objectName: "settingsSpeechSpeed"
            width: Math.min(parent.width, 420)
            accessibleName: "Speed of audiobooks and episodes"
            enabled: root.entry !== null && !root.busy
            value: root.entry !== null && typeof root.entry.value === "number" ? root.entry.value / 100 : 1
            onChosen: rate => root.write(done => root.store.saveSetting(root.settingKey, Math.round(rate * 100), done))
        }

        DesktopErrorText {
            id: errorLabel
            objectName: "settingsSpeechSpeedError"
            width: parent.width
            text: root.errorMessage || (root.unavailable ? "Your speed could not be loaded." : "")
            typeRole: DesktopTheme.text.caption
        }

        Row {
            visible: root.hasChoice || root.unavailable
            spacing: 8

            DesktopButton {
                id: resetButton
                objectName: "settingsSpeechSpeedReset"
                visible: root.hasChoice
                text: "Reset to default"
                variant: "ghost"
                size: "sm"
                enabled: !root.busy
                onClicked: root.write(done => root.store.resetSetting(root.settingKey, done))
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsSpeechSpeedRetry"
                visible: root.unavailable
                text: "Retry"
                variant: "ghost"
                size: "sm"
                onClicked: root.store.loadSettings()
            }
        }
    }
}
