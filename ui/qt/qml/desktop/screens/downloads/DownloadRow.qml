import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One download: its state on the server until the file is here, then its state on this computer.
 * The row's buttons ask the page to act.
 */
Rectangle {
    id: root
    /**
     * `id`, `title`, `view` (see DownloadsPage), `server` (the row of `GET /api/downloads`, or null),
     * `local` (the entry of the transfer service, or null) and `deviceName` when another device
     * asked for it.
     */
    property var download: ({ id: "", title: "", view: "", server: null, local: null, deviceName: "" })
    property var downloads: null
    property bool busy: false

    /** The last `transferProgress()` since `local` changed; a transfer that goes on does not change `local`. */
    property var progress: null

    readonly property double receivedBytes: Number((root.progress || root.local || { receivedBytes: 0 }).receivedBytes)
    readonly property double sizeBytes: Number((root.progress || root.local || { sizeBytes: 0 }).sizeBytes)
    readonly property var server: root.download.server
    readonly property var local: root.download.local
    readonly property string view: root.download.view === "transferring" && root.sizeBytes > 0
        && root.receivedBytes >= root.sizeBytes ? "verifying" : root.download.view
    readonly property var actions: root.actionsOf(root.view)
    readonly property bool narrow: root.width < 620

    /** One of `play`, `pause`, `resume`, `fetch`, `retryTransfer`, `retry`, `reveal`, `delete` and `dismiss`. */
    signal requested(string action)

    implicitHeight: content.implicitHeight + 28
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card

    onLocalChanged: root.progress = null

    readonly property var labels: ({
        queued: ["Queued", "info"], preparing: ["Preparing", "info"], paused: ["Paused", "warning"],
        toFetch: ["Ready to save", "info"], elsewhere: ["Ready for another device", "secondary"],
        transferring: ["Saving", "info"], verifying: ["Verifying", "info"], transferPaused: ["Paused", "warning"],
        transferFailed: ["Not saved", "danger"], missing: ["File missing", "danger"], saved: ["On this computer", "success"],
        failed: ["Failed", "danger"], expired: ["Expired", "secondary"], cancelled: ["Cancelled", "secondary"],
        released: ["Fetched", "secondary"]
    })

    function actionsOf(view) {
        const fetchable = root.server && (root.server.state === "ready" || root.server.state === "fetched");
        switch (view) {
        case "queued": case "preparing": case "paused": return [["delete", "Cancel"]];
        case "toFetch": return [["fetch", "Save to this computer"], ["delete", "Delete"]];
        case "elsewhere": return [["delete", "Delete"]];
        case "transferring": return [["pause", "Pause"], ["delete", "Delete"]];
        case "verifying": return [["delete", "Delete"]];
        case "transferPaused": return [["resume", "Resume"], ["delete", "Delete"]];
        case "transferFailed": return [["retryTransfer", "Try again"], ["delete", "Delete"]];
        case "missing": return (fetchable ? [["fetch", "Save again"]] : []).concat([["delete", "Remove"]]);
        case "saved": return [["play", "Play"], ["reveal", "Show in folder"], ["delete", "Delete"]];
        case "failed": return [["retry", "Try again"], ["dismiss", "Hide"]];
        default: return [["dismiss", "Hide"]];
        }
    }

    function statusText() {
        const progress = root.server ? root.server.progressPercent || 0 : 0;
        switch (root.view) {
        case "queued":
            return DownloadText.reason(root.server.reason || "slot")
                + (root.server.queuePosition ? " · position " + root.server.queuePosition : "");
        case "preparing": return (DownloadText.stages[root.server.stage] || "Preparing") + " · " + progress + "%";
        case "paused": return DownloadText.reason(root.server.reason || "live_playback");
        case "elsewhere": return "That device fetches the file itself";
        case "transferring":
            return DownloadText.bytes(root.receivedBytes) + (root.sizeBytes > 0 ? " of " + DownloadText.bytes(root.sizeBytes) : "");
        case "transferPaused":
            return DownloadText.textOf(DownloadText.pauseReasons, root.local.pauseReason || "user")
                + (root.sizeBytes > 0 ? " at " + DownloadText.bytes(root.receivedBytes) + " of " + DownloadText.bytes(root.sizeBytes) : "");
        case "transferFailed": return DownloadText.textOf(DownloadText.transferFailures, root.local.failure);
        case "missing": return "The file is no longer in " + root.local.folder;
        case "failed": case "cancelled": return root.server.reason ? DownloadText.reason(root.server.reason) : "";
        case "expired": return "The server removed the file before it was fetched";
        case "released": return "The server no longer keeps the file";
        default: return "";
        }
    }

    function factsText() {
        const row = root.server;
        const size = root.view === "saved" ? root.sizeBytes : (row ? row.fileBytes : null);
        const deadline = row && (row.state === "ready" || row.state === "fetched") ? DownloadText.dateTime(row.purgeAfter) : "";
        return [
            size ? DownloadText.bytes(size) : (row && row.estimate ? "about " + DownloadText.bytes(row.estimate.estimatedBytes) : ""),
            row ? DownloadText.selection(row.selection) : (root.local.original ? "Original" : ""),
            row && row.estimate ? "quality score " + Number(row.estimate.meanScore).toFixed(1) : "",
            root.download.deviceName ? "for " + root.download.deviceName : "",
            "added " + DownloadText.dateTime(row ? row.createdAt : root.local.createdAt),
            deadline.length > 0 ? "on the server until " + deadline : ""
        ].filter(part => part.length > 0).join(" · ");
    }

    Connections {
        target: root.downloads
        ignoreUnknownSignals: true
        function onTransferProgress(downloadId, receivedBytes, sizeBytes) {
            if (downloadId === root.download.id) root.progress = { receivedBytes: receivedBytes, sizeBytes: sizeBytes };
        }
    }

    GridLayout {
        id: content
        x: 14
        y: 14
        width: parent.width - 28
        columns: root.narrow ? 1 : 2
        columnSpacing: 16
        rowSpacing: 10

        Column {
            Layout.fillWidth: true
            Layout.minimumWidth: 0
            spacing: 6

            DesktopText {
                objectName: "downloadRowTitle"
                width: parent.width
                text: root.download.title
                typeRole: DesktopTheme.text.body
                fontWeight: DesktopTheme.font.weightMedium
                color: DesktopTheme.color.foreground
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopBadge {
                    objectName: "downloadRowState"
                    text: (root.labels[root.view] || ["", ""])[0]
                    variant: (root.labels[root.view] || ["", ""])[1]
                }

                DesktopText {
                    objectName: "downloadRowStatus"
                    width: Math.min(implicitWidth, parent.width)
                    visible: text.length > 0
                    text: root.statusText()
                    typeRole: DesktopTheme.text.bodySm
                    color: root.view === "failed" || root.view === "transferFailed" || root.view === "missing"
                        ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                    fit: "wrap"
                }
            }

            Rectangle {
                id: track
                readonly property double fraction: root.view === "preparing" ? (root.server.progressPercent || 0) / 100
                    : (root.sizeBytes > 0 ? root.receivedBytes / root.sizeBytes : 0)
                objectName: "downloadRowProgress"
                width: parent.width
                height: 4
                radius: 2
                visible: root.view === "preparing" || root.view === "transferring" || root.view === "transferPaused"
                color: DesktopTheme.color.muted

                Rectangle {
                    width: parent.width * Math.max(0, Math.min(1, track.fraction))
                    height: parent.height
                    radius: 2
                    color: DesktopTheme.color.primary
                }
            }

            DesktopText {
                objectName: "downloadRowFacts"
                width: parent.width
                text: root.factsText()
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }

        Row {
            Layout.alignment: root.narrow ? Qt.AlignLeft : Qt.AlignRight | Qt.AlignVCenter
            spacing: 6

            Repeater {
                model: root.actions
                delegate: DesktopButton {
                    objectName: "downloadAction-" + modelData[0]
                    text: modelData[1]
                    size: "sm"
                    variant: index === 0 && root.actions.length > 1 ? "secondary" : "ghost"
                    enabled: !root.busy
                    Accessible.name: modelData[1] + ": " + root.download.title
                    onClicked: root.requested(modelData[0])
                }
            }
        }
    }
}
