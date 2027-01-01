import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An episode in the context panel: what is known of it, what the member can do with it, and for an administrator its file. */
DetailsPane {
    id: root
    property var client: null
    property var controller: null
    property string episodeId: ""
    /** The panel is on screen, or was since the episode was selected. */
    property bool active: true

    readonly property var episode: episodeRead.value
    readonly property alias administered: administeredRead
    readonly property alias showLink: showLink
    readonly property alias buttons: buttons
    readonly property alias pageLink: pageLink
    readonly property alias notes: notes
    readonly property alias correctionButtons: correctionButtons
    readonly property alias corrections: corrections
    readonly property alias actions: episodeActions

    readonly property string path: PodcastRoutes.episode(root.episodeId)
    readonly property bool pageOpen: DesktopSelection.path() === root.path
    readonly property var file: administeredRead.value || ({})

    signal navigateRequested(string path)

    read: episodeRead
    coverIcon: "podcasts"

    data: [
        ClientRead {
            id: episodeRead
            client: root.client
            active: root.active
            name: root.episodeId.length > 0 ? "podcasts.episode" : ""
            parameters: ({ episodeId: root.episodeId, dates: SystemDates.words })
        },
        ClientRead {
            id: administeredRead
            client: root.client
            active: root.active
            name: root.isAdmin && root.episodeId.length > 0 ? "podcasts.administeredEpisode" : ""
            parameters: ({ episodeId: root.episodeId, dates: SystemDates.words })
        },
        PodcastEpisodeActions {
            id: episodeActions
            client: root.client
            controller: root.controller
            episode: root.episode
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
            text: administeredRead.loading ? "Loading the file…" : administeredRead.errorMessage
        },
        Column {
            width: parent.width
            visible: administeredRead.value !== null
            spacing: 4

            DesktopText {
                objectName: "episodePath"
                width: parent.width
                visible: text.length > 0
                text: String(root.file.path || "")
                typeRole: DesktopTheme.text.monoSm
                fit: "wrap"
            }

            Repeater {
                model: [root.file.condition === "awaited" ? root.file.plays : root.file.sizeText, root.file.dateDoubt].filter(line => line)
                delegate: DetailsLine {
                    required property string modelData
                    quiet: true
                    text: modelData
                }
            }
        },
        CorrectionButtons {
            id: correctionButtons
            choices: corrections.episodeChoices
            onChosen: id => corrections.start(id, root.episode)
        }
    ]

    Column {
        width: parent.width
        spacing: 4

        DetailsLink {
            id: showLink
            label: "From"
            names: root.episode ? [root.episode.show.title] : []
            onChosen: root.navigateRequested(PodcastRoutes.show(root.episode.show.publicId))
        }

        DetailsLine {
            objectName: "episodeFacts"
            quiet: true
            text: String(root.item.factsText || "")
        }

        DoneMark {
            visible: root.item.isFinished === true
            text: String(root.item.progressText || "")
        }
    }

    PlayAndMarks {
        id: buttons
        actions: episodeActions
    }

    DesktopTextLink {
        id: pageLink
        objectName: "episodePageLink"
        visible: !root.pageOpen
        text: "Notes and chapters"
        onClicked: root.navigateRequested(root.path)
    }

    PodcastNotes {
        id: notes
        width: parent.width
        visible: !root.pageOpen && notes.parts.length > 0
        parts: root.item.notes || []
    }
}
