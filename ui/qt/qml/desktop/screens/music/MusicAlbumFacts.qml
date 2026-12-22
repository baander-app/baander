import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What is known of a release: its type, label, catalog number and identifiers. A fact without a value is left out. */
Flow {
    id: root
    property var album: ({})

    readonly property var facts: [
        { label: "Type", value: root.album.type },
        { label: "Year", value: root.album.year },
        { label: "Label", value: root.album.label },
        { label: "Catalog #", value: root.album.catalogNumber },
        { label: "Country", value: root.album.country },
        { label: "Barcode", value: root.album.barcode },
        { label: "Language", value: root.album.language },
        { label: "Disambiguation", value: root.album.disambiguation },
        { label: "MusicBrainz release group", value: root.album.mbid },
        { label: "MusicBrainz release", value: root.album.releaseMbid }
    ].filter(fact => fact.value !== undefined && fact.value !== null && fact.value !== "")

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
