import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A book in the context panel: what is known of it, what the member can do with it, and for an administrator its files
 * with the corrections.
 */
DetailsPane {
    id: root
    property var client: null
    property var controller: null
    property string bookId: ""
    /** The panel is on screen, or was since the book was selected. */
    property bool active: true

    readonly property alias administered: administeredRead
    readonly property var book: bookRead.value
    readonly property alias buttons: buttons
    readonly property alias authorLinks: authorLinks
    readonly property alias seriesLink: seriesLink
    readonly property alias chaptersLink: chaptersLink
    readonly property alias fileList: fileList
    readonly property alias correctionButtons: correctionButtons
    readonly property alias corrections: corrections
    readonly property alias actions: bookActions

    readonly property string series: String(root.item.series || "")

    signal navigateRequested(string path)

    read: bookRead
    coverIcon: "audiobook"
    subtitle: String(root.item.subtitle || "")

    data: [
        ClientRead {
            id: bookRead
            client: root.client
            active: root.active
            name: root.bookId.length > 0 ? "audiobooks.book" : ""
            parameters: ({ audiobookId: root.bookId })
        },
        // A member hears only where the files lie in the book.
        ClientRead {
            id: administeredRead
            client: root.client
            active: root.active
            name: root.isAdmin && root.bookId.length > 0 ? "audiobooks.administered" : ""
            parameters: ({ audiobookId: root.bookId })
        },
        AudiobookActions {
            id: bookActions
            client: root.client
            controller: root.controller
            book: root.book
        },
        AudiobookCorrections {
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
            text: administeredRead.loading ? "Loading files…" : administeredRead.errorMessage
        },
        DesktopText {
            visible: text.length > 0
            text: administeredRead.value ? administeredRead.value.filesText : ""
            heading: true
            fontWeight: 600
        },
        ListView {
            id: fileList
            objectName: "audiobookFiles"
            width: parent.width
            height: Math.min(contentHeight, DesktopTheme.scaled(288))
            visible: count > 0
            clip: true
            boundsBehavior: Flickable.StopAtBounds
            keyNavigationEnabled: false
            activeFocusOnTab: contentHeight > height
            Accessible.role: Accessible.List
            Accessible.name: "Files"
            ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
            model: DesktopRowModel { items: administeredRead.value ? administeredRead.value.files : [] }
            delegate: AudiobookFileRow {
                required property var model
                width: ListView.view.width
                file: JSON.parse(model.json)
            }

            DesktopFocusRing { inset: true }
        },
        CorrectionButtons {
            id: correctionButtons
            choices: corrections.choices
            onChosen: id => corrections.start(id, root.book)
        }
    ]

    Column {
        width: parent.width
        spacing: 4

        DetailsLink {
            id: authorLinks
            label: "By"
            names: root.item.authors || []
            onChosen: name => root.navigateRequested(AudiobookRoutes.author(name))
        }

        DetailsLine {
            objectName: "audiobookNarrators"
            text: root.item.narratorsText ? "Read by " + root.item.narratorsText : ""
        }

        DetailsLink {
            id: seriesLink
            label: root.item.placeText ? root.item.placeText + " of" : "Part of"
            names: root.series.length > 0 ? [root.series] : []
            onChosen: name => root.navigateRequested(AudiobookRoutes.seriesNamed(name))
        }

        DetailsLine {
            objectName: "audiobookFacts"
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
        actions: bookActions
    }

    DesktopTextLink {
        id: chaptersLink
        objectName: "audiobookAllChapters"
        visible: DesktopSelection.path() !== AudiobookRoutes.book(root.bookId)
        text: "All chapters"
        onClicked: root.navigateRequested(AudiobookRoutes.book(root.bookId))
    }

    DetailsLine {
        objectName: "audiobookDescription"
        text: String(root.item.description || "")
    }
}
