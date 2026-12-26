import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Downloads tab of admin media: every member's downloads, their storage use and discard. */
FocusScope {
    id: root
    objectName: "adminMediaDownloadsTab"

    property var client: null

    readonly property alias downloads: downloadsRead.rows
    readonly property var storage: downloadsRead.value
    readonly property bool loaded: root.storage !== null
    readonly property alias loadError: downloadsRead.errorMessage
    property var discardTarget: null
    property bool discarding: false
    property string discardError: ""

    anchors.fill: parent
    focus: false

    ClientRead { id: downloadsRead; client: root.client; name: "adminMedia.downloads"; held: root.discarding }
    ClientActions { id: actions; client: root.client }

    DesktopRowModel {
        id: downloadRows
        keyField: "id"
        items: root.downloads
    }

    function askDiscard(download) {
        root.discardTarget = download
        root.discardError = ""
        discardDialog.open()
    }

    function discard() {
        root.discarding = true
        root.discardError = ""
        actions.call("adminMedia.discardDownload", { download: root.discardTarget.id }, function(answer) {
            root.discarding = false
            if (!answer.ok) {
                root.discardError = "The download was not discarded: " + answer.error
                discardDialog.open()
            } else {
                root.discardTarget = null
            }
            downloadsRead.refresh()
        })
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            DesktopText {
                width: parent.width
                text: "Every member’s offline downloads and the storage they use. Files already on devices stay there."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }

            Row {
                visible: !root.loaded && downloadsRead.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading downloads…"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "downloadsLoadError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "The downloads could not be loaded: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: downloadsRead.retry()
            }

            OpsStatCard {
                objectName: "downloadsStorage"
                width: Math.min(parent.width, 280)
                visible: root.loadError.length === 0 && root.loaded
                label: "Download storage"
                value: root.loaded ? root.storage.usedText : ""
                sub: root.loaded ? "of " + root.storage.limitText + " limit" : ""
            }

            DesktopText {
                objectName: "downloadsEmpty"
                visible: root.loaded && root.loadError.length === 0 && root.downloads.length === 0
                text: "No downloads yet."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            DesktopCard {
                width: parent.width
                visible: root.loadError.length === 0 && root.downloads.length > 0
                title: "Member downloads"

                Column {
                    width: parent.width
                    spacing: 10

                    Column {
                        width: parent.width
                        spacing: 10

                        ArrowGroup {}

                        Repeater {
                            model: downloadRows
                            delegate: RowLayout {
                                id: row
                                readonly property var download: JSON.parse(model.json)
                                readonly property string title: String(download.title || "—")

                                objectName: "downloadRow-" + String(download.id || "")
                                width: parent.width
                                spacing: 12

                                Column {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    spacing: 2

                                    DesktopText {
                                        objectName: "downloadTitle"
                                        width: parent.width
                                        text: row.title
                                        textFormat: Text.PlainText
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                    }
                                    DesktopText {
                                        objectName: "downloadOwner"
                                        width: parent.width
                                        text: row.download.ownerText
                                        textFormat: Text.PlainText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        fit: "wrap"
                                    }
                                    DesktopText {
                                        objectName: "downloadState"
                                        width: parent.width
                                        text: row.download.stateText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.foreground
                                        fit: "wrap"
                                    }
                                }

                                DesktopButton {
                                    objectName: "downloadDiscard-" + String(row.download.id || "")
                                    Layout.alignment: Qt.AlignVCenter
                                    visible: row.download.canDiscard
                                    enabled: !root.discarding
                                    text: root.discarding && root.discardTarget && root.discardTarget.id === row.download.id
                                        ? "Discarding…" : "Discard"
                                    size: "sm"
                                    variant: "secondary"
                                    Accessible.name: "Discard the download of " + row.title
                                    onClicked: root.askDiscard(row.download)
                                }
                            }
                        }
                    }

                    OpsNotice {
                        width: parent.width
                        text: downloadsRead.moreError
                        kind: "error"
                    }

                    DesktopButton {
                        objectName: "downloadsLoadMore"
                        visible: !downloadsRead.complete
                        text: downloadsRead.loadingMore ? "Loading..." : "Load more"
                        size: "sm"
                        variant: "outline"
                        enabled: !downloadsRead.loadingMore
                        onClicked: downloadsRead.more()
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: discardDialog
        objectName: "downloadsDiscardDialog"
        title: "Discard this download?"
        message: root.discardTarget
            ? String(root.discardTarget.title || root.discardTarget.id)
                + " is cancelled or the server’s copy of its file is released, freeing download storage. Files already on devices stay there."
            : ""
        confirmText: "Discard"
        danger: true
        holdsInput: false
        contentComponent: root.discardError.length > 0 ? discardFailure : null
        onAccepted: root.discard()
    }

    Component {
        id: discardFailure
        OpsNotice {
            objectName: "downloadsDiscardError"
            text: root.discardError
            kind: "error"
        }
    }
}
