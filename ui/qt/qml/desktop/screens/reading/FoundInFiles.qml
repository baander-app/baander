import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The issues or books that have the searched words, each with its cover, its name and the places in it. */
Column {
    id: root
    /** The `ClientRead` of the search. */
    required property var read
    property var router: null
    /** What was searched. */
    property string words: ""
    /**
     * What was found, as `{ publicId, name, title, line, coverUrl, allText, finds }`. `allText` leads to all finds when there are
     * more of them.
     */
    property var entries: []
    property string loadingText: ""
    /** The member of a find that names it among the others. */
    property string findKey: ""
    /** Whether the name of a place stands above its text instead of before it. */
    property bool stacked: root.narrow
    /** Whether there is only little room beside the covers. */
    readonly property bool narrow: root.width < DesktopTheme.scaled(560)
    readonly property bool answered: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value !== null

    readonly property alias stateView: stateView
    readonly property alias message: message
    readonly property alias cards: cards

    signal titleOpened(var entry)
    signal findOpened(var entry, var find)
    signal allRequested(var entry)

    spacing: 16

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        loadingText: root.loadingText
        onRetryRequested: root.read.retry()
    }

    DesktopText {
        id: message
        objectName: "pageSearchMessage"
        width: parent.width
        visible: root.answered
        text: root.answered ? String(root.read.value.message || "") : ""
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
            model: DesktopRowModel { items: root.entries }

            delegate: Rectangle {
                id: card
                readonly property var entry: JSON.parse(model.json)
                readonly property alias titleLink: titleLink
                readonly property alias rows: rows
                readonly property alias allLink: allLink

                width: parent.width
                height: Math.max(cover.height, found.height) + 32
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card

                Accessible.role: Accessible.Grouping
                Accessible.name: card.entry.name

                PrintedCover {
                    id: cover
                    x: 16
                    y: 16
                    width: root.narrow ? 56 : 80
                    height: Math.round(width * 3 / 2)
                    radius: DesktopTheme.radius.sm
                    picture: card.entry.coverUrl || ""
                }

                Column {
                    id: found
                    x: cover.x + cover.width + 16
                    y: 16
                    width: Math.max(0, card.width - x - 16)

                    DesktopTextLink {
                        id: titleLink
                        readonly property string positionKey: "title:" + card.entry.publicId
                        width: Math.min(implicitWidth, parent.width)
                        text: card.entry.title
                        typeRoleOverride: DesktopTheme.text.body
                        foregroundOverride: DesktopTheme.color.foreground
                        onClicked: root.titleOpened(card.entry)
                    }

                    DesktopText {
                        width: parent.width
                        visible: text.length > 0
                        text: card.entry.line || ""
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
                            model: card.entry.finds

                            delegate: FoundPage {
                                required property var modelData
                                width: parent.width
                                found: modelData
                                stacked: root.stacked
                                positionKey: "find:" + card.entry.publicId + ":" + modelData[root.findKey]
                                onOpened: root.findOpened(card.entry, modelData)
                            }
                        }
                    }

                    DesktopTextLink {
                        id: allLink
                        readonly property string positionKey: "all:" + card.entry.publicId
                        visible: text.length > 0
                        text: card.entry.allText || ""
                        onClicked: root.allRequested(card.entry)
                    }
                }
            }
        }
    }
}
