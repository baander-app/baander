import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A book in the context panel: what is known of it, what the member can do with it, and for an administrator its files with
 * the corrections.
 */
DetailsPane {
    id: root
    property var client: null
    property string bookId: ""
    /** The panel is on screen, or was since the book was selected. */
    property bool active: true

    readonly property alias administered: administeredRead
    readonly property var book: bookRead.value
    readonly property alias readButton: readButton
    readonly property alias favoriteButton: favoriteButton
    readonly property alias markRepeater: markRepeater
    readonly property alias downloadButton: downloadButton
    readonly property alias authorLinks: authorLinks
    readonly property alias seriesLink: seriesLink
    readonly property alias chaptersLink: chaptersLink
    readonly property alias files: files
    readonly property alias correctionButtons: correctionButtons
    readonly property alias corrections: corrections
    readonly property alias actions: bookActions
    readonly property string series: String(root.item.series || "")

    signal navigateRequested(string path)

    read: bookRead
    coverIcon: "ebooks"
    coverHeight: 288

    data: [
        ClientRead {
            id: bookRead
            client: root.client
            active: root.active
            name: root.bookId.length > 0 ? "books.book" : ""
            parameters: ({ bookId: root.bookId })
        },
        ClientRead {
            id: administeredRead
            client: root.client
            active: root.active
            name: root.isAdmin && root.bookId.length > 0 ? "books.administered" : ""
            parameters: ({ bookId: root.bookId })
        },
        BookActions {
            id: bookActions
            client: root.client
            router: ({ navigate: path => root.navigateRequested(path) })
            book: root.book
        },
        BookCorrections {
            id: corrections
            client: root.client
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
            text: administeredRead.value ? administeredRead.value.filesTitle : ""
            heading: true
            fontWeight: 600
        },
        Repeater {
            id: files
            model: DesktopRowModel { items: administeredRead.value ? administeredRead.value.files : [] }
            delegate: Column {
                id: fileItem
                required property var model
                readonly property var file: JSON.parse(model.json)
                readonly property alias separateButton: separateButton
                width: parent ? parent.width : 0
                spacing: 4

                DetailsLine {
                    text: fileItem.file.path
                    typeRole: DesktopTheme.text.monoSm
                }

                DetailsLine {
                    quiet: true
                    text: fileItem.file.factsText
                }

                DesktopButton {
                    id: separateButton
                    visible: fileItem.file.separable === true
                    text: "Separate file"
                    Accessible.name: "Separate file " + fileItem.file.path
                    size: "sm"
                    variant: "outline"
                    onClicked: corrections.start("separate", root.book, fileItem.file)
                }
            }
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
            onChosen: name => root.navigateRequested(BookRoutes.author(name))
        }

        DetailsLink {
            id: seriesLink
            label: root.item.numberText ? root.item.numberText + " of" : "Part of"
            names: root.series.length > 0 ? [root.series] : []
            onChosen: name => root.navigateRequested(BookRoutes.seriesNamed(name))
        }

        DetailsLine {
            objectName: "bookFacts"
            quiet: true
            text: String(root.item.factsText || "")
        }

        DetailsLine {
            objectName: "bookProblem"
            quiet: true
            text: String(root.item.problemText || "")
        }

        DoneMark {
            visible: root.item.isRead === true && root.item.isBegun !== true
            text: "Read"
        }
    }

    Flow {
        width: parent.width
        spacing: 8

        DesktopButton {
            id: readButton
            objectName: "bookDetailsRead"
            visible: bookActions.readable
            text: String(root.item.openText || "")
            variant: "primary"
            onClicked: bookActions.read()
        }

        DesktopButton {
            id: favoriteButton
            objectName: "bookDetailsFavorite"
            text: bookActions.favoriteText
            variant: "outline"
            enabled: !bookActions.busy
            onClicked: bookActions.switchFavorite()
        }

        Repeater {
            id: markRepeater
            model: bookActions.marks
            delegate: DesktopButton {
                required property var modelData
                objectName: modelData.read ? "bookDetailsMarkRead" : "bookDetailsMarkUnread"
                text: modelData.label
                variant: "outline"
                enabled: !bookActions.busy
                onClicked: bookActions.mark(modelData.read)
            }
        }

        DesktopButton {
            id: downloadButton
            objectName: "bookDetailsDownload"
            readonly property bool busy: BookDownloads.isRunning(root.book)
            visible: root.item.canDownload === true
            text: downloadButton.busy ? "Downloading…" : "Download"
            variant: "outline"
            enabled: !downloadButton.busy
            onClicked: BookDownloads.ask(root.book)
        }
    }

    DesktopTextLink {
        id: chaptersLink
        objectName: "bookAllChapters"
        visible: bookActions.readable && DesktopSelection.path() !== BookRoutes.book(root.bookId)
        text: "All chapters"
        onClicked: root.navigateRequested(BookRoutes.book(root.bookId))
    }

    DetailsLine {
        objectName: "bookDescription"
        text: String(root.item.description || "")
    }
}
