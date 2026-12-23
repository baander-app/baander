import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Home page of a media type that has nothing but its recent items. The server has no dedicated podcast, concert or
 * ebook endpoints yet.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: ""
    property string title: "Media"
    property string subtitle: ""
    property string recentLabel: "Recently Played"
    property string emptyText: "No recent items yet"
    property string iconName: "browse"
    property string mediaType: "music"
    property int limit: 10

    readonly property string state: recentRead.loading ? "loading" : (recentRead.errorMessage.length > 0 ? "error" : "ready")
    readonly property alias errorMessage: recentRead.errorMessage
    readonly property alias items: recentRead.rows
    readonly property alias read: recentRead

    readonly property alias header: header
    readonly property alias loadingSpinner: loadingSpinner
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias itemsRepeater: itemsRepeater

    function focusInitial() { root.forceActiveFocus(); }

    ClientRead {
        id: recentRead
        client: root.client
        name: "activity.recent"
        parameters: ({ mediaType: root.mediaType, limit: root.limit })
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 20

            ExtrasPageHeader {
                id: header
                width: parent.width
                title: root.title
                subtitle: root.subtitle
                iconName: root.iconName
            }

            DesktopSpinner {
                id: loadingSpinner
                visible: root.state === "loading"
                running: root.state === "loading"
                anchors.horizontalCenter: parent.horizontalCenter
            }

            DesktopErrorState {
                id: errorState
                width: parent.width
                height: 220
                visible: root.state === "error"
                title: "Could not load " + root.title.toLowerCase()
                message: root.errorMessage
                onRetryRequested: recentRead.retry()
            }

            DesktopEmptyState {
                id: emptyState
                width: parent.width
                height: 280
                visible: root.state === "ready" && root.items.length === 0
                title: root.emptyText
                description: root.mediaType === "podcasts"
                    ? "Play something from the server's recent items to see it here."
                    : (root.mediaType === "concerts"
                        ? "No concerts have been recorded in your recent activity."
                        : "No ebooks are in your recent activity yet.")
                iconName: root.iconName
            }

            Column {
                width: parent.width
                spacing: 12
                visible: root.state === "ready" && root.items.length > 0

                DesktopText {
                    width: parent.width
                    text: root.recentLabel
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                Flow {
                    width: parent.width
                    spacing: 14

                    Repeater {
                        id: itemsRepeater
                        model: root.items

                        delegate: Rectangle {
                            readonly property var itemData: modelData
                            width: 160
                            height: 218
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: DesktopTheme.color.border

                            Column {
                                anchors.fill: parent
                                anchors.margins: 10
                                spacing: 8

                                DesktopArtwork {
                                    width: 140
                                    height: 150
                                    source: itemData ? itemData.artworkUrl : ""
                                    iconName: root.iconName
                                    iconSize: 26
                                }

                                DesktopText {
                                    width: parent.width
                                    text: itemData && itemData.title ? String(itemData.title) : "Unknown"
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: itemData && itemData.subtitle && String(itemData.subtitle).length > 0
                                    text: itemData && itemData.subtitle ? String(itemData.subtitle) : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
