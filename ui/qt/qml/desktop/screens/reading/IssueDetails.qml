import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An issue in the context panel: what is known of it, what the member can do with it, and for an administrator its files
 * with the corrections.
 */
Item {
    id: root
    property var client: null
    property string issueId: ""
    /** The panel is on screen, or was since the issue was selected. */
    property bool active: true

    readonly property alias read: issueRead
    readonly property var issue: issueRead.value
    readonly property alias openButton: openButton
    readonly property alias markRepeater: markRepeater
    readonly property alias downloadButton: downloadButton
    readonly property alias copiesRepeater: copiesRepeater
    readonly property alias correctionRepeater: correctionRepeater
    readonly property alias corrections: corrections
    readonly property alias actions: issueActions

    signal navigateRequested(string path)

    ClientRead {
        id: issueRead
        client: root.client
        active: root.active
        name: root.issueId.length > 0 ? "reading.issue" : ""
        parameters: ({ issueId: root.issueId, dates: SystemDates.words })
    }

    IssueActions {
        id: issueActions
        client: root.client
        issue: root.issue
        router: ({ navigate: path => root.navigateRequested(path) })
    }

    IssueCorrections {
        id: corrections
        client: root.client
    }

    DesktopSpinner {
        anchors.centerIn: parent
        visible: issueRead.loading
        width: 20
        height: 20
    }

    DesktopErrorState {
        objectName: "issueDetailsError"
        anchors.fill: parent
        anchors.margins: 16
        visible: !issueRead.loading && issueRead.errorMessage.length > 0
        title: "Details unavailable"
        message: issueRead.errorMessage
        retryText: issueRead.notFound ? "" : "Try again"
        onRetryRequested: issueRead.retry()
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: !issueRead.loading && root.issue !== null

        Column {
            id: content
            readonly property var issue: root.issue || ({})
            readonly property var publication: content.issue.publication || ({})
            x: 12
            width: Math.max(0, root.width - 24)
            topPadding: 4
            bottomPadding: 16
            spacing: 16

            PrintedCover {
                width: parent.width
                height: 288
                radius: DesktopTheme.radius.lg
                picture: content.issue.coverUrl || ""
            }

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    objectName: "issueDetailsTitle"
                    width: parent.width
                    text: String(content.publication.title || "")
                    heading: true
                    typeRole: DesktopTheme.text.title
                    fit: "wrap"
                }

                DesktopText {
                    objectName: "issueDetailsIssue"
                    width: parent.width
                    visible: text.length > 0
                    text: String(content.issue.issueLine || "")
                    typeRole: DesktopTheme.text.subtitle
                    fit: "wrap"
                }

                Repeater {
                    model: [content.issue.factsLine, content.issue.problemText].filter(line => line)
                    delegate: DesktopText {
                        required property string modelData
                        width: content.width
                        text: modelData
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        fit: "wrap"
                    }
                }

                DoneMark {
                    visible: content.issue.isRead === true
                    text: "Read"
                }
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopButton {
                    id: openButton
                    objectName: "issueDetailsOpen"
                    text: String(content.issue.openText || "Open")
                    variant: "primary"
                    onClicked: issueActions.open()
                }

                Repeater {
                    id: markRepeater
                    model: issueActions.marks
                    delegate: DesktopButton {
                        required property var modelData
                        objectName: modelData.read ? "issueDetailsMarkRead" : "issueDetailsMarkUnread"
                        text: modelData.label
                        variant: "outline"
                        enabled: !issueActions.busy
                        onClicked: issueActions.mark(modelData.read)
                    }
                }

                DesktopButton {
                    id: downloadButton
                    objectName: "issueDetailsDownload"
                    readonly property bool busy: IssueDownloads.isRunning(root.issue)
                    visible: content.issue.canDownload === true
                    text: downloadButton.busy ? "Downloading…" : "Download"
                    variant: "outline"
                    enabled: !downloadButton.busy
                    onClicked: IssueDownloads.ask(root.issue)
                }
            }

            DesktopTextLink {
                objectName: "issueDetailsAllIssues"
                text: "All issues of this title"
                onClicked: root.navigateRequested("/reading/publications/" + encodeURIComponent(content.publication.publicId))
            }

            Column {
                objectName: "issueDetailsAdministration"
                width: parent.width
                visible: content.issue.copies !== undefined
                spacing: 16

                Rectangle {
                    width: parent.width
                    height: 1
                    color: DesktopTheme.color.border
                }

                DesktopText {
                    text: String(content.issue.copiesTitle || "")
                    heading: true
                    fontWeight: 600
                }

                Repeater {
                    id: copiesRepeater
                    model: DesktopRowModel { items: content.issue.copies || [] }
                    delegate: Column {
                        id: copyItem
                        readonly property var copy: JSON.parse(model.json)
                        readonly property alias separateButton: separateButton
                        width: parent ? parent.width : 0
                        spacing: 4

                        DesktopText {
                            width: parent.width
                            text: copyItem.copy.path
                            typeRole: DesktopTheme.text.monoSm
                            fit: "wrap"
                        }

                        DesktopText {
                            width: parent.width
                            text: copyItem.copy.factsText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopButton {
                            id: separateButton
                            visible: copyItem.copy.separable
                            text: "Separate copy"
                            Accessible.name: "Separate copy " + copyItem.copy.path
                            size: "sm"
                            variant: "outline"
                            onClicked: corrections.start("separate", root.issue, copyItem.copy)
                        }
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 8

                    Repeater {
                        id: correctionRepeater
                        model: corrections.choices
                        delegate: DesktopButton {
                            required property var modelData
                            objectName: "issueCorrection-" + modelData.id
                            text: modelData.label
                            size: "sm"
                            variant: "outline"
                            onClicked: corrections.start(modelData.id, root.issue)
                        }
                    }
                }
            }
        }
    }
}
