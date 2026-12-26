import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Whether a film in full screen may change the refresh rate of its monitor, stored on the device. */
DesktopCard {
    id: root

    property var settings: null
    property bool saveFailed: false

    title: "Match the screen to the film"

    Column {
        width: parent.width
        spacing: 8

        Row {
            width: parent.width
            spacing: 12

            DesktopText {
                width: Math.max(0, parent.width - toggle.width - 12)
                text: "In full screen, set the screen to the frame rate of the film, so that motion is even. The screen goes dark for a moment when that changes. The resolution stays the same."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }

            DesktopSwitch {
                id: toggle
                objectName: "settingsRefreshRateMatching"
                accessibleName: root.title
                checked: root.settings !== null && root.settings.refreshRateMatching === true
                onToggled: function(value) {
                    root.saveFailed = !root.settings.setRefreshRateMatching(value)
                    toggle.checked = Qt.binding(() => root.settings !== null && root.settings.refreshRateMatching === true)
                }
            }
        }

        DesktopErrorText {
            objectName: "settingsRefreshRateMatchingError"
            width: parent.width
            text: root.saveFailed ? "Unable to save this setting. Try again." : ""
            typeRole: DesktopTheme.text.caption
        }
    }
}
