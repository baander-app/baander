import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Downloads tab of admin media: every member's downloads, their storage use and discard. */
FocusScope {
    id: root
    objectName: "adminMediaDownloadsTab"

    property var api: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    readonly property alias downloads: downloadsRead.rows
    readonly property alias meta: downloadsRead.meta
    readonly property bool loaded: downloadsRead.value !== null
    readonly property alias loadError: downloadsRead.errorMessage
    property var discardTarget: null
    property bool discarding: false
    property string discardError: ""

    readonly property var discardableStates: ["queued", "preparing", "paused", "ready", "fetched"]
    readonly property var stateLabels: ({
        queued: "Queued", preparing: "Preparing", paused: "Paused", ready: "Ready", fetched: "Fetched",
        expired: "Expired", failed: "Failed", cancelled: "Cancelled", released: "Released"
    })
    readonly property var reasonLabels: ({
        slot: "Waiting for a slot", storage: "Waiting for storage", live_playback: "Paused for live playback",
        estimate: "Paused for an estimate", source_unavailable: "Source unavailable",
        source_changed: "Source changed", encoder_unavailable: "Encoder unavailable",
        server_storage_full: "Download storage full", encode_failed: "Encode failed",
        run_time_exceeded: "Run time exceeded", target_exceeded: "Target size exceeded",
        member: "Cancelled by member", permission_revoked: "Permission revoked",
        access_revoked: "Access revoked", account_departed: "Account ended",
        admin: "Discarded by administrator"
    })

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    DesktopLiveRead {
        id: downloadsRead
        api: root.effectiveApi
        path: "/api/admin/downloads"
        families: ["admin-media"]
        sampleInterval: 5000
        held: root.discarding
    }

    DesktopRowModel {
        id: downloadRows
        keyField: "id"
        items: root.downloads
    }

    Component.onCompleted: downloadsRead.load()

    function askDiscard(download) {
        root.discardTarget = download
        root.discardError = ""
        discardDialog.open()
    }

    function discard() {
        const download = root.discardTarget
        root.discarding = true
        root.discardError = ""
        net.remove("/api/admin/downloads/" + encodeURIComponent(download.id), {}, function(response) {
            root.discarding = false
            if (!response || !response.ok) {
                root.discardError = "The download was not discarded: " + fmt.apiError(response)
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
                onActionActivated: downloadsRead.load()
            }

            OpsStatCard {
                objectName: "downloadsStorage"
                width: Math.min(parent.width, 280)
                visible: root.loadError.length === 0 && root.loaded
                label: "Download storage"
                value: fmt.bytes(root.meta.storageInUseBytes)
                sub: "of " + fmt.bytes(root.meta.storageLimitBytes) + " limit"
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
                                    text: [row.download.userName || "—", row.download.userId, "device " + row.download.device]
                                        .filter(function(part) { return !!part }).join(" · ")
                                    textFormat: Text.PlainText
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    fit: "wrap"
                                }
                                DesktopText {
                                    objectName: "downloadState"
                                    width: parent.width
                                    text: [
                                        root.stateLabels[row.download.state] || row.download.state,
                                        row.download.reason ? (root.reasonLabels[row.download.reason] || row.download.reason) : "",
                                        fmt.bytes(row.download.sizeBytes),
                                        fmt.durationSeconds(row.download.ageSeconds) + " old"
                                    ].filter(function(part) { return !!part }).join(" · ")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.foreground
                                    fit: "wrap"
                                }
                            }

                            DesktopButton {
                                objectName: "downloadDiscard-" + String(row.download.id || "")
                                Layout.alignment: Qt.AlignVCenter
                                visible: root.discardableStates.indexOf(row.download.state) >= 0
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
