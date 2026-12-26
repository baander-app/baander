import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** About Bånder metadata attribution and the optional admin entry. */
Column {
    id: root

    property bool showAdmin: false
    property string version: "v0.1.0"

    readonly property alias adminButton: adminButton
    readonly property alias versionLabel: versionLabel
    readonly property alias tmdbAttribution: tmdbAttribution
    readonly property alias tvdbAttribution: tvdbAttribution

    signal adminRequested()

    spacing: 12

    Rectangle {
        width: root.width
        implicitHeight: aboutColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: aboutColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 6

            DesktopText {
                width: parent.width
                text: "Bånder"
                typeRole: DesktopTheme.text.body
                fontWeight: 600
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Self-hosted media library server"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopText {
                id: versionLabel
                objectName: "settingsAboutVersion"
                width: parent.width
                text: root.version
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopMetadataAttribution {
                id: tmdbAttribution
                objectName: "settingsAboutTmdb"
                width: parent.width
                provider: "tmdb"
            }

            DesktopMetadataAttribution {
                id: tvdbAttribution
                objectName: "settingsAboutTvdb"
                width: parent.width
                provider: "tvdb"
            }
        }
    }

    Rectangle {
        width: root.width
        visible: root.showAdmin
        implicitHeight: adminRow.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Row {
            id: adminRow
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 12

            Column {
                width: Math.max(0, parent.width - adminButton.width - 12)
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: "Administration"
                    heading: true
                    typeRole: DesktopTheme.text.body
                    fontWeight: 500
                    color: DesktopTheme.color.cardForeground
                }

                DesktopText {
                    width: parent.width
                    text: "System status, jobs, configuration"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopButton {
                id: adminButton
                objectName: "settingsAdminButton"
                text: "Admin"
                size: "sm"
                variant: "outline"
                onClicked: root.adminRequested()
            }
        }
    }
}
