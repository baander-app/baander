import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A book in the context panel: what is known of it, what the member can do with it, and for an administrator its files
 * with the corrections.
 */
Item {
    id: root
    property var client: null
    property var controller: null
    property bool isAdmin: false
    property string bookId: ""
    /** The panel is on screen, or was since the book was selected. */
    property bool active: true

    readonly property alias read: bookRead
    readonly property alias administered: administeredRead
    readonly property var book: bookRead.value
    readonly property alias playButton: playButton
    readonly property alias markRepeater: markRepeater
    readonly property alias authorRepeater: authorRepeater
    readonly property alias seriesLink: seriesLink
    readonly property alias chaptersLink: chaptersLink
    readonly property alias fileList: fileList
    readonly property alias correctionRepeater: correctionRepeater
    readonly property alias corrections: corrections
    readonly property alias actions: bookActions

    signal navigateRequested(string path)

    ClientRead {
        id: bookRead
        client: root.client
        active: root.active
        name: root.bookId.length > 0 ? "audiobooks.book" : ""
        parameters: ({ audiobookId: root.bookId })
    }

    // A member hears only where the files lie in the book.
    ClientRead {
        id: administeredRead
        client: root.client
        active: root.active
        name: root.isAdmin && root.bookId.length > 0 ? "audiobooks.administered" : ""
        parameters: ({ audiobookId: root.bookId })
    }

    AudiobookActions {
        id: bookActions
        client: root.client
        controller: root.controller
        book: root.book
    }

    AudiobookCorrections {
        id: corrections
        client: root.client
        offered: root.isAdmin
    }

    component Line: DesktopText {
        width: parent.width
        typeRole: DesktopTheme.text.bodySm
        fit: "wrap"
    }

    DesktopSpinner {
        anchors.centerIn: parent
        visible: bookRead.loading
        width: 20
        height: 20
    }

    DesktopErrorState {
        objectName: "audiobookDetailsError"
        anchors.fill: parent
        anchors.margins: 16
        visible: !bookRead.loading && bookRead.errorMessage.length > 0
        title: "Details unavailable"
        message: bookRead.errorMessage
        retryText: bookRead.notFound ? "" : "Try again"
        onRetryRequested: bookRead.retry()
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: !bookRead.loading && root.book !== null

        Column {
            id: content
            readonly property var book: root.book || ({})
            readonly property string series: String(content.book.series || "")
            x: 12
            width: Math.max(0, root.width - 24)
            topPadding: 4
            bottomPadding: 16
            spacing: 16

            AudiobookCover {
                width: parent.width
                height: width
                radius: DesktopTheme.radius.lg
                book: root.book
            }

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    objectName: "audiobookDetailsTitle"
                    width: parent.width
                    text: String(content.book.title || "")
                    heading: true
                    typeRole: DesktopTheme.text.title
                    fit: "wrap"
                }

                DesktopText {
                    width: parent.width
                    visible: text.length > 0
                    text: String(content.book.subtitle || "")
                    typeRole: DesktopTheme.text.subtitle
                    fit: "wrap"
                }

                Flow {
                    width: parent.width
                    visible: authorRepeater.count > 0
                    spacing: 6

                    DesktopText {
                        height: DesktopTheme.scaled(24)
                        text: "By"
                        typeRole: DesktopTheme.text.bodySm
                    }

                    Repeater {
                        id: authorRepeater
                        model: content.book.authors || []
                        delegate: DesktopTextLink {
                            required property string modelData
                            objectName: "audiobookAuthor-" + modelData
                            width: Math.min(implicitWidth, content.width)
                            height: DesktopTheme.scaled(24)
                            text: modelData
                            onClicked: root.navigateRequested(AudiobookRoutes.author(modelData))
                        }
                    }
                }

                Line {
                    objectName: "audiobookNarrators"
                    visible: String(content.book.narratorsText || "").length > 0
                    text: "Read by " + content.book.narratorsText
                }

                Flow {
                    width: parent.width
                    visible: content.series.length > 0
                    spacing: 6

                    DesktopText {
                        height: DesktopTheme.scaled(24)
                        text: content.book.placeText ? content.book.placeText + " of" : "Part of"
                        typeRole: DesktopTheme.text.bodySm
                    }

                    DesktopTextLink {
                        id: seriesLink
                        objectName: "audiobookSeries"
                        width: Math.min(implicitWidth, content.width)
                        height: DesktopTheme.scaled(24)
                        text: content.series
                        onClicked: root.navigateRequested(AudiobookRoutes.seriesNamed(content.series))
                    }
                }

                Line {
                    objectName: "audiobookFacts"
                    text: String(content.book.factsText || "")
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DoneMark {
                    visible: content.book.isFinished === true
                    text: String(content.book.progressText || "")
                }
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopButton {
                    id: playButton
                    objectName: "audiobookDetailsPlay"
                    text: bookActions.playText
                    iconName: bookActions.isPlaying ? "pause" : "play"
                    variant: "primary"
                    onClicked: bookActions.play()
                }

                Repeater {
                    id: markRepeater
                    model: bookActions.marks
                    delegate: DesktopButton {
                        required property var modelData
                        objectName: modelData.finished ? "audiobookMarkFinished" : "audiobookMarkUnfinished"
                        text: modelData.label
                        variant: "outline"
                        enabled: !bookActions.busy
                        onClicked: bookActions.mark(modelData.finished)
                    }
                }
            }

            DesktopTextLink {
                id: chaptersLink
                objectName: "audiobookAllChapters"
                visible: DesktopSelection.path() !== AudiobookRoutes.book(root.bookId)
                text: "All chapters"
                onClicked: root.navigateRequested(AudiobookRoutes.book(root.bookId))
            }

            Line {
                objectName: "audiobookDescription"
                visible: text.length > 0
                text: String(content.book.description || "")
            }

            Column {
                objectName: "audiobookAdministration"
                width: parent.width
                visible: root.isAdmin
                spacing: 16

                Rectangle {
                    width: parent.width
                    height: 1
                    color: DesktopTheme.color.border
                }

                DesktopErrorText {
                    width: parent.width
                    failed: administeredRead.errorMessage.length > 0
                    text: administeredRead.loading ? "Loading files…" : administeredRead.errorMessage
                }

                DesktopText {
                    visible: text.length > 0
                    text: administeredRead.value ? administeredRead.value.filesText : ""
                    heading: true
                    fontWeight: 600
                }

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
                }

                Flow {
                    width: parent.width
                    spacing: 8

                    Repeater {
                        id: correctionRepeater
                        model: corrections.choices
                        delegate: DesktopButton {
                            required property var modelData
                            objectName: "audiobookCorrection-" + modelData.id
                            text: modelData.label
                            size: "sm"
                            variant: "outline"
                            onClicked: corrections.start(modelData.id, root.book)
                        }
                    }
                }
            }
        }
    }
}
