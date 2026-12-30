import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The pages of all issues that have the searched words, under their issues. */
Column {
    id: root
    /** The `ClientRead` of `reading.search`. */
    required property var read
    property var router: null
    /** What was searched. */
    property string words: ""

    /** Whether there is only little room beside the covers. */
    readonly property bool narrow: root.width < DesktopTheme.scaled(560)
    readonly property bool answered: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value !== null
    readonly property alias stateView: stateView
    readonly property alias message: message
    readonly property alias cards: cards

    spacing: 16

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        loadingText: "Searching the pages…"
        onRetryRequested: root.read.retry()
    }

    DesktopText {
        id: message
        objectName: "pageSearchMessage"
        width: parent.width
        visible: root.answered
        text: root.answered ? root.read.value.message : ""
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"

        DesktopAnnouncement {
            item: message
            text: message.text
            urgent: false
        }
    }

    Column {
        width: Math.min(parent.width, DesktopTheme.scaled(960))
        spacing: 16

        ArrowGroup {}

        Repeater {
            id: cards
            model: DesktopRowModel { items: root.answered ? root.read.value.issues : [] }
            delegate: Rectangle {
                id: card
                readonly property var match: JSON.parse(model.json)
                readonly property var issue: card.match.issue
                readonly property alias titleLink: titleLink
                readonly property alias rows: rows

                width: parent.width
                height: Math.max(cover.height, found.height) + 32
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                Accessible.role: Accessible.Grouping
                Accessible.name: card.issue.fullName

                IssueCover {
                    id: cover
                    x: 16
                    y: 16
                    width: root.narrow ? 56 : 80
                    height: Math.round(width * 3 / 2)
                    radius: DesktopTheme.radius.sm
                    issue: card.issue
                }

                Column {
                    id: found
                    x: cover.x + cover.width + 16
                    y: 16
                    width: Math.max(0, card.width - x - 16)

                    DesktopTextLink {
                        id: titleLink
                        readonly property string positionKey: "issue:" + card.issue.publicId
                        width: Math.min(implicitWidth, parent.width)
                        text: card.issue.publication.title
                        typeRoleOverride: DesktopTheme.text.body
                        foregroundOverride: DesktopTheme.color.foreground
                        onClicked: root.router.navigate(ReadingRoutes.issue(card.issue.publicId))
                    }

                    DesktopText {
                        width: parent.width
                        visible: text.length > 0
                        text: card.issue.designationLine
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Item { width: 1; height: 8 }

                    Column {
                        x: -8
                        width: parent.width + 16
                        spacing: 2

                        Repeater {
                            id: rows
                            model: card.match.pages
                            delegate: FoundPage {
                                required property var modelData
                                width: parent.width
                                found: modelData
                                stacked: root.narrow
                                positionKey: "page:" + card.issue.publicId + ":" + modelData.page
                                onOpened: root.router.navigate(ReadingRoutes.issuePage(card.issue.publicId, modelData.page, root.words))
                            }
                        }
                    }
                }
            }
        }
    }
}
