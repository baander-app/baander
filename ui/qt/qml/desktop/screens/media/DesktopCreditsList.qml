import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The credits of a movie, a series or an episode, page by page. A person's card asks to open the person. */
Item {
    id: root
    /** A `ClientRead` of the credits. */
    required property var read
    property string title: "Credits"

    readonly property bool ready: !root.read.loading && root.read.errorMessage.length === 0
    readonly property alias stateView: stateViewItem
    readonly property alias repeater: creditsRepeater
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias titleText: titleLabel

    signal personRequested(string publicId)

    function creditName(credit) {
        return credit && credit.name ? String(credit.name) : "Unknown";
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.personRequested(String(publicId));
    }

    implicitHeight: column.implicitHeight
    height: implicitHeight

    Column {
        id: column
        width: parent.width
        spacing: 10

        DesktopText {
            id: titleLabel
            text: root.title
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }

        MediaStateView {
            id: stateViewItem
            width: parent.width
            loading: root.read.loading
            errorMessage: root.read.errorMessage
            empty: root.read.empty
            emptyTitle: "No credits available."
            loadingText: "Loading credits…"
            onRetryRequested: root.read.retry()
        }

        Flow {
            width: parent.width
            spacing: 12
            visible: root.ready && !root.read.empty

            ArrowGroup {}

            Repeater {
                id: creditsRepeater
                model: DesktopRowModel { items: root.read.rows }
                delegate: DesktopTile {
                    id: creditCard
                    readonly property var credit: JSON.parse(model.json)
                    width: 240
                    height: DesktopTheme.scaled(64)
                    positionKey: String(credit.publicId)
                    accessibleName: [root.creditName(credit), credit.roleLine].filter(part => part).join(", ")
                    radius: DesktopTheme.radius.md
                    surface: "transparent"
                    hoveredSurface: DesktopTheme.color.highlight
                    outline: "transparent"
                    onActivated: root.openPerson(credit.personPublicId)

                    Row {
                        anchors.fill: parent
                        anchors.margins: 6
                        spacing: 10

                        DesktopArtwork {
                            width: 38
                            height: 52
                            radius: DesktopTheme.radius.sm
                            source: creditCard.credit.profileUrl
                                ? String(creditCard.credit.profileUrl) : ""
                            iconName: "artists"
                            iconSize: 16
                        }

                        Column {
                            width: Math.max(0, parent.width - 48)
                            anchors.verticalCenter: parent.verticalCenter
                            spacing: 2

                            DesktopText {
                                width: parent.width
                                text: root.creditName(creditCard.credit)
                                typeRole: DesktopTheme.text.bodySm
                                fontWeight: 500
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                width: parent.width
                                text: creditCard.credit.roleLine
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }
        }

        Row {
            width: parent.width
            spacing: 8
            visible: root.ready && root.read.pages > 1

            DesktopButton {
                id: previousButtonItem
                text: "Previous"
                size: "sm"
                variant: "ghost"
                enabled: root.read.page > 1
                onClicked: root.read.page -= 1
            }

            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: root.read.page + " / " + root.read.pages
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                id: nextButtonItem
                text: "Next"
                size: "sm"
                variant: "ghost"
                enabled: root.read.page < root.read.pages
                onClicked: root.read.page += 1
            }
        }
    }
}
