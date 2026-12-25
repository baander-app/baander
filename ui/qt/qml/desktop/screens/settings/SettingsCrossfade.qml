import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Whether music fades from one song into the next, and over how many seconds. */
Rectangle {
    id: root

    property var store: null

    readonly property var player: root.store ? root.store.player : null
    readonly property var payload: root.player ? root.player.payload : ({})
    readonly property bool loaded: root.player !== null && root.player.loaded
    readonly property bool crossfadeEnabled: root.payload.crossfadeEnabled === true
    readonly property real crossfadeDuration: typeof root.payload.crossfadeDuration === "number"
        ? root.payload.crossfadeDuration : 5
    readonly property string errorMessage: root.player ? root.player.errorMessage : ""

    readonly property alias switchItem: toggle
    readonly property alias lengthSlider: lengthSlider
    readonly property alias lengthLabel: lengthLabel
    readonly property alias errorLabel: errorLabel
    readonly property alias retryButton: retryButton

    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1
    radius: DesktopTheme.radius.lg
    implicitWidth: 320
    implicitHeight: content.implicitHeight + 32

    function save(changes) {
        if (root.store) root.store.savePlayerPreferences(changes)
    }

    Column {
        id: content
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 12

        Row {
            width: parent.width
            spacing: 12

            Column {
                width: Math.max(0, parent.width - toggle.width - 12)
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Crossfade"
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    width: parent.width
                    text: "Fade the end of each song into the start of the next one."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopSwitch {
                id: toggle
                objectName: "settingsCrossfadeSwitch"
                accessibleName: "Crossfade"
                enabled: root.loaded
                onToggled: function(value) { root.save({ crossfadeEnabled: value }) }
            }
        }

        // A click sets the switch itself, which would end a plain binding.
        Binding {
            target: toggle
            property: "checked"
            value: root.crossfadeEnabled
        }

        Row {
            width: parent.width
            spacing: 12

            DesktopText {
                id: lengthTitle
                anchors.verticalCenter: parent.verticalCenter
                text: "Length"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            DesktopSlider {
                id: lengthSlider
                objectName: "settingsCrossfadeLength"
                accessibleName: "Crossfade length"
                valueText: lengthLabel.text
                anchors.verticalCenter: parent.verticalCenter
                width: Math.max(80, parent.width - lengthTitle.width - lengthLabel.width - 24)
                from: 1
                to: 12
                stepSize: 1
                value: root.crossfadeDuration
                enabled: root.loaded && root.crossfadeEnabled
                onCommitted: function(value) {
                    if (!lengthSlider.canceled) root.save({ crossfadeDuration: value })
                }
            }

            DesktopText {
                id: lengthLabel
                objectName: "settingsCrossfadeLengthValue"
                width: DesktopTheme.scaled(48)
                anchors.verticalCenter: parent.verticalCenter
                horizontalAlignment: Text.AlignRight
                text: lengthSlider.control.value + " s"
                typeRole: DesktopTheme.text.bodySm
                mono: true
                color: DesktopTheme.color.cardForeground
            }
        }

        Row {
            width: parent.width
            visible: root.errorMessage.length > 0
            spacing: 8

            DesktopText {
                id: errorLabel
                objectName: "settingsCrossfadeError"
                width: Math.max(100, parent.width - (retryButton.visible ? retryButton.width + 8 : 0))
                text: root.errorMessage
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                id: retryButton
                objectName: "settingsCrossfadeRetry"
                visible: !root.loaded
                text: "Retry"
                variant: "ghost"
                size: "sm"
                onClicked: root.store.loadPlayerPreferences()
            }
        }
    }
}
