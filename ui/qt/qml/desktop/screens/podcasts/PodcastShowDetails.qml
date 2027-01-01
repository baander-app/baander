import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A show in the context panel: what is known of it, and for an administrator its folder with the corrections. */
DetailsPane {
    id: root
    property var client: null
    property string showId: ""
    /** The panel is on screen, or was since the show was selected. */
    property bool active: true

    readonly property var show: showRead.value
    /** What the server knows of the feed, for an administrator; null for a show from a folder. */
    readonly property var feed: administeredRead.value ? administeredRead.value.feed || null : null
    readonly property alias administered: administeredRead
    readonly property alias pageLink: pageLink
    readonly property alias notes: notes
    readonly property alias correctionButtons: correctionButtons
    readonly property alias corrections: corrections

    readonly property string path: PodcastRoutes.show(root.showId)

    signal navigateRequested(string path)

    read: showRead
    coverIcon: "podcasts"

    data: [
        ClientRead {
            id: showRead
            client: root.client
            active: root.active
            name: root.showId.length > 0 ? "podcasts.show" : ""
            parameters: ({ showId: root.showId, dates: SystemDates.words, utcOffset: SystemDates.utcOffset() })
        },
        ClientRead {
            id: administeredRead
            client: root.client
            active: root.active
            name: root.isAdmin && root.showId.length > 0 ? "podcasts.administeredShow" : ""
            parameters: ({ showId: root.showId })
        },
        PodcastCorrections {
            id: corrections
            client: root.client
            offered: root.isAdmin
        }
    ]

    administration: [
        DetailsRule {},
        DesktopErrorText {
            width: parent.width
            failed: administeredRead.errorMessage.length > 0
            text: administeredRead.loading ? "Loading the folder…" : administeredRead.errorMessage
        },
        Column {
            objectName: "showFeed"
            width: parent.width
            visible: root.feed !== null
            spacing: 4

            DesktopText {
                objectName: "showFeedAddress"
                width: parent.width
                text: root.feed ? String(root.feed.address || "") : ""
                typeRole: DesktopTheme.text.monoSm
                fit: "wrap"
            }

            Repeater {
                model: (root.feed ? root.feed.lines : [])
                    .map(line => line.at ? line.text + " " + new Date(line.at).toLocaleString(Qt.locale(), Locale.ShortFormat) + "." : line.text)
                delegate: DetailsLine {
                    required property string modelData
                    quiet: true
                    text: modelData
                }
            }

            DesktopErrorText {
                objectName: "showFeedFailure"
                width: parent.width
                text: root.feed ? String(root.feed.failureText || "") : ""
            }
        },
        DesktopText {
            objectName: "showFolder"
            width: parent.width
            visible: text.length > 0
            text: administeredRead.value ? String(administeredRead.value.folder || "") : ""
            typeRole: DesktopTheme.text.monoSm
            fit: "wrap"
        },
        CorrectionButtons {
            id: correctionButtons
            choices: corrections.showChoices
            onChosen: id => corrections.start(id, root.show)
        }
    ]

    Column {
        width: parent.width
        spacing: 4

        DetailsLine {
            objectName: "showAuthor"
            text: root.item.author ? "By " + root.item.author : ""
        }

        DetailsLine {
            quiet: true
            text: String(root.item.episodesText || "")
        }

        DetailsLine {
            objectName: "showUnanswered"
            quiet: true
            text: String(root.item.unansweredText || "")
        }
    }

    DesktopTextLink {
        id: pageLink
        objectName: "showPageLink"
        visible: DesktopSelection.path() !== root.path
        text: "All episodes"
        onClicked: root.navigateRequested(root.path)
    }

    PodcastNotes {
        id: notes
        width: parent.width
        visible: notes.parts.length > 0
        parts: root.item.notes || []
    }
}
