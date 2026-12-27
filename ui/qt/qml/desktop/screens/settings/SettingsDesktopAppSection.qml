import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Settings of this installation of the desktop client, stored on the device. */
Column {
    id: root

    property var settings: null

    signal tvModeRequested()

    spacing: 10

    /** A switch for one setting. `save` gets the new value and returns false when it cannot be stored. */
    component Setting: DesktopCard {
        id: card

        property string name: ""
        property string description: ""
        property string failure: "Unable to save this setting. Try again."
        property bool on: false
        property var save: null
        property bool saveFailed: false

        width: parent ? parent.width : implicitWidth

        Column {
            width: parent.width
            spacing: 8

            Row {
                width: parent.width
                spacing: 12

                DesktopText {
                    width: Math.max(0, parent.width - toggle.width - 12)
                    text: card.description
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopSwitch {
                    id: toggle
                    objectName: card.name
                    accessibleName: card.title
                    checked: card.on
                    onToggled: function(value) {
                        card.saveFailed = !card.save(value)
                        toggle.checked = Qt.binding(() => card.on)
                    }
                }
            }

            DesktopErrorText {
                objectName: card.name + "Error"
                width: parent.width
                visible: card.saveFailed
                text: card.failure
                typeRole: DesktopTheme.text.caption
            }
        }
    }

    Setting {
        name: "settingsHardwareDecoding"
        title: "Hardware decoding"
        description: "Decode video on the graphics card. Turn it off if video shows artefacts or the app crashes. A change applies the next time a video starts."
        failure: "Unable to save the hardware decoding setting. Try again."
        on: root.settings !== null && root.settings.hardwareDecoding
        save: value => root.settings.setHardwareDecoding(value)
    }

    Setting {
        name: "settingsRefreshRateMatching"
        title: "Match the screen to the film"
        description: "In full screen, set the screen to the frame rate of the film, so that motion is even. The screen goes dark for a moment when that changes. The resolution stays the same."
        on: root.settings !== null && root.settings.refreshRateMatching === true
        save: value => root.settings.setRefreshRateMatching(value)
    }

    Setting {
        name: "settingsKeepPlaying"
        title: "Keep playing when the window is closed"
        description: "Music and radio go on, and the tray icon opens the window again. Without a tray icon, closing the window ends the app."
        on: root.settings !== null && root.settings.keepPlayingWhenClosed === true
        save: value => root.settings.setKeepPlayingWhenClosed(value)
    }

    Setting {
        name: "settingsDesktopNotifications"
        title: "Show notifications on the desktop"
        description: "New notifications also appear while you use another window."
        on: root.settings !== null && root.settings.desktopNotifications === true
        save: value => root.settings.setDesktopNotifications(value)
    }

    DesktopCard {
        width: parent.width
        title: "TV mode"

        Row {
            width: parent.width
            spacing: 12

            DesktopText {
                width: Math.max(0, parent.width - tvModeButton.width - 12)
                text: "The view for a television, with large text, for a remote control or the arrow keys."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                id: tvModeButton
                objectName: "settingsTvModeButton"
                text: "Switch to TV mode"
                size: "sm"
                variant: "secondary"
                onClicked: root.tvModeRequested()
            }
        }
    }
}
