import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Settings of this installation of the desktop client, stored on the device. */
DesktopCard {
    id: root

    property var settings: null
    property bool saveFailed: false

    title: "Hardware decoding"

    Column {
        width: parent.width
        spacing: 8

        Row {
            width: parent.width
            spacing: 12

            DesktopText {
                width: Math.max(0, parent.width - toggle.width - 12)
                text: "Decode video on the graphics card. Turn it off if video shows artefacts or the app crashes. A change applies the next time a video starts."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopSwitch {
                id: toggle
                objectName: "settingsHardwareDecoding"
                accessibleName: root.title
                checked: root.settings !== null && root.settings.hardwareDecoding
                onToggled: function(value) {
                    root.saveFailed = !root.settings.setHardwareDecoding(value)
                    toggle.checked = Qt.binding(function() {
                        return root.settings !== null && root.settings.hardwareDecoding
                    })
                }
            }
        }

        DesktopText {
            objectName: "settingsHardwareDecodingError"
            width: parent.width
            visible: root.saveFailed
            text: "Unable to save the hardware decoding setting. Try again."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
