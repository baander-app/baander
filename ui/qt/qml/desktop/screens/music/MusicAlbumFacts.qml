import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What is known of a release: its type, label, catalog number and identifiers. */
Flow {
    id: root
    property var album: ({})

    readonly property var facts: (root.album.facts || []).filter(fact => fact.code !== "tracks" && fact.code !== "duration")

    spacing: 24

    Repeater {
        model: root.facts

        delegate: Column {
            id: fact
            required property var modelData
            spacing: 2

            DesktopText {
                text: fact.modelData.label
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            DesktopText {
                width: Math.min(implicitWidth, root.width)
                text: String(fact.modelData.value)
                typeRole: DesktopTheme.text.monoSm
                color: DesktopTheme.color.foreground
                wrapMode: Text.WrapAnywhere
                elide: Text.ElideNone
            }
        }
    }
}
