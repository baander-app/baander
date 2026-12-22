import QtQuick
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The member's downloads: rows of `GET /api/downloads` joined with the files on this computer, the
 * downloads folder and its space. A download of this computer that the server has finished starts
 * its transfer by itself. Signed out, or with the server unreachable, the files here stay listed
 * and play; when several accounts have files here, a signed-out page asks whose to show.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "downloads"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null

    property var serverRows: []
    /** `loading`, `ready` or `error`; an error keeps the rows that were read before. */
    property string listState: "loading"
    property string listError: ""
    /** The device whose downloads are listed; empty for all of them. */
    property string shownDeviceId: ""
    /** IDs of rows with a request of this page under way, and of rows hidden until the page opens again. */
    property var busyIds: []
    property var hiddenIds: []
    /** Downloads whose transfer this page has started or whose file it has deleted: neither starts by itself. */
    property var settledIds: ({})
    property int generation: 0
    property var deleteTarget: null
    readonly property bool cancelling: root.deleteTarget !== null
        && ["queued", "preparing", "paused"].indexOf(root.deleteTarget.view) >= 0

    readonly property bool online: root.downloads !== null && root.downloads.online
    readonly property bool accountShown: root.downloads !== null && root.downloads.account.userId !== undefined
    readonly property bool accountChoice: !root.online && root.downloads !== null && root.downloads.accounts.length > 1
    readonly property var localRows: root.downloads !== null ? root.downloads.downloads : []
    readonly property var rows: root.joinRows()
    /** The list's model holds IDs only, so a changed row keeps its delegate and focus. */
    property var rowIds: []
    /** Row data by ID. Rows that have left the list stay here, because their delegates outlive them. */
    property var rowsById: ({})
    readonly property var deviceOptions: [{ label: "All devices", value: "" }].concat(client.devices.map(device => ({
        label: String(device.name || device.publicId) + (device.publicId === client.deviceId ? " (this computer)" : ""),
        value: String(device.publicId)
    })))

    readonly property alias client: client
    readonly property alias dialog: downloadDialog
    readonly property alias deleteDialog: deleteDialog
    readonly property alias rowRepeater: rowRepeater

    signal signInRequested()

    anchors.fill: parent
    activeFocusOnTab: true

    onRowsChanged: {
        const byId = Object.assign({}, root.rowsById);
        for (const row of root.rows) byId[row.id] = row;
        root.rowsById = byId;
        const ids = root.rows.map(row => row.id);
        if (liveReload.differs(root.rowIds, ids)) root.rowIds = ids;
    }
    onOnlineChanged: if (root.online) root.load()
    Component.onCompleted: root.load()

    function focusInitial() { root.forceActiveFocus(); }

    function load() {
        if (root.downloads) root.downloads.refresh();
        if (!root.online) {
            root.listState = "ready";
            return;
        }
        root.listState = "loading";
        root.fetch(null);
    }

    /** With `done`, the read keeps what is shown when it fails. */
    function fetch(done) {
        const generation = ++root.generation;
        client.loadDevices(function(devices) {
            client.http.get("/api/downloads", {}, function(response) {
                if (generation !== root.generation) {
                    if (done) done(false);
                    return;
                }
                const failed = [devices, response].find(answer => !client.http.ok(answer));
                if (failed) {
                    if (!done || root.listState !== "ready") {
                        root.listError = DownloadText.failure(failed, "Try again.");
                        root.listState = "error";
                    }
                    if (done) done(false);
                    return;
                }
                const answer = client.http.arrayOf(client.http.payload(response));
                if (liveReload.differs(root.serverRows, answer)) root.serverRows = answer;
                root.listState = "ready";
                root.startFinished();
                if (done) done(true);
            });
        });
    }

    /** Fetches each file the server has finished for this computer, once. */
    function startFinished() {
        if (!root.online) return;
        for (const row of root.serverRows) {
            if (row.state !== "ready" || !client.fetchable(row) || root.settledIds[row.id]
                || root.downloads.download(row.id).downloadId) continue;
            root.settledIds[row.id] = true;
            root.downloads.startTransfer(row, {});
        }
    }

    function viewOf(server, local) {
        const state = server ? server.state : "";
        if (local && local.status === "ready") return "saved";
        if (["queued", "preparing", "paused", "failed"].indexOf(state) >= 0) return state;
        if (local) {
            return { transferring: "transferring", paused: "transferPaused", failed: "transferFailed", missing: "missing" }[local.status];
        }
        if (state === "ready" || state === "fetched") return server.device === client.deviceId ? "toFetch" : "elsewhere";
        return state;
    }

    function titleOf(server, local, id) {
        const kept = root.downloads ? root.downloads.titleOf(id) : {};
        if (kept.title) return kept.title;
        if (local) return local.title;
        return server.video ? "Video " + server.video : "A deleted video";
    }

    /** What the person has removed needs no row: their cancelled downloads and files fetched before. */
    function isGone(row) {
        return !row.local && (row.view === "released" || (row.view === "cancelled" && row.server.reason === "member"));
    }

    function joinRows() {
        const locals = {};
        for (const entry of root.localRows) locals[entry.downloadId] = entry;
        const known = {};
        const rows = (root.online ? root.serverRows : []).map(function(server) {
            const local = locals[server.id] || null;
            known[server.id] = true;
            const device = server.device === client.deviceId ? null : client.devices.find(entry => entry.publicId === server.device);
            return {
                id: String(server.id), server: server, local: local, view: root.viewOf(server, local),
                title: root.titleOf(server, local, server.id),
                deviceName: server.device === client.deviceId ? "" : String(device ? device.name : "another device")
            };
        });
        for (let i = root.localRows.length - 1; i >= 0; --i) {
            const local = root.localRows[i];
            if (known[local.downloadId]) continue;
            rows.push({
                id: String(local.downloadId), server: null, local: local, view: root.viewOf(null, local),
                title: root.titleOf(null, local, local.downloadId), deviceName: ""
            });
        }
        return rows.filter(row => !root.isGone(row) && root.hiddenIds.indexOf(row.id) < 0
            && (root.shownDeviceId.length === 0
                || (row.server ? row.server.device : client.deviceId) === root.shownDeviceId));
    }

    function setBusy(id, busy) {
        root.busyIds = root.busyIds.filter(entry => entry !== id).concat(busy ? [id] : []);
    }

    /** Sends one change of a server row; `done` takes the row as the server answers it. */
    function change(id, send, fallback, done) {
        root.setBusy(id, true);
        // An answer to a read that began before would bring the old row back.
        root.generation += 1;
        send(function(response) {
            root.setBusy(id, false);
            if (!client.http.ok(response)) {
                client.report(response, fallback);
                return;
            }
            const row = client.http.payload(response);
            if (row && row.id) root.adopt(row);
            if (done) done(row);
        });
    }

    function adopt(row) {
        const known = root.serverRows.some(entry => entry.id === row.id);
        root.serverRows = known ? root.serverRows.map(entry => entry.id === row.id ? row : entry) : [row].concat(root.serverRows);
        root.startFinished();
    }

    function act(row, action) {
        if (action === "play") root.controller.playDownload(row.local);
        else if (action === "pause") root.downloads.pause(row.id);
        else if (action === "resume") root.downloads.resume(row.id);
        else if (action === "reveal") root.downloads.reveal(row.id);
        else if (action === "fetch") root.downloads.startTransfer(row.server, {});
        else if (action === "retryTransfer") root.retryTransfer(row);
        else if (action === "retry") root.retry(row);
        else if (action === "dismiss") root.hiddenIds = root.hiddenIds.concat([row.id]);
        else if (action === "delete") {
            root.deleteTarget = row;
            deleteDialog.open();
        }
    }

    /** The server's row has a transfer URL of this sign-in, where the entry's may be refused. */
    function retryTransfer(row) {
        if (row.server && client.fetchable(row.server)) root.downloads.startTransfer(row.server, {});
        else root.downloads.resume(row.id);
    }

    function retry(row) {
        const path = "/api/downloads/" + encodeURIComponent(row.id) + "/retry";
        root.change(row.id, done => client.http.post(path, {}, done), "Could not start the download again.", function(next) {
            // A source that changed is prepared as a new download.
            if (!next || next.id === row.id) return;
            root.downloads.rememberTitle(String(next.id), root.downloads.titleOf(row.id));
            root.hiddenIds = root.hiddenIds.concat([row.id]);
        });
    }

    function deleteDownload(row) {
        root.settledIds[row.id] = true;
        if (row.local && !root.downloads.remove(row.id)) return;
        const kept = row.server && ["queued", "preparing", "paused", "ready", "fetched"].indexOf(row.server.state) >= 0;
        if (!kept) {
            if (row.server) root.hiddenIds = root.hiddenIds.concat([row.id]);
            return;
        }
        root.change(row.id, done => client.http.remove("/api/downloads/" + encodeURIComponent(row.id), done),
                    "The server still keeps its copy. Try to delete it again.", null);
    }

    function deleteMessage(row) {
        if (!row) return "";
        if (root.cancelling) return "The server stops preparing “" + row.title + "”.";
        if (!row.local) return "The server deletes its copy of “" + row.title + "”.";
        return "“" + row.title + "” " + (row.view === "missing" ? "leaves the list" : "is deleted from this computer")
            + (row.server ? ", and the server deletes its copy." : ".");
    }

    function openByVideoId() {
        const id = videoField.text.trim();
        if (id.length > 0) downloadDialog.openFor({ videoId: id }, "");
    }

    DownloadRequests {
        id: client
        api: root.api
        downloads: root.downloads
    }

    DesktopLiveReload {
        id: liveReload
        families: ["downloads"]
        // The server does not announce a changed queue position.
        sampleInterval: root.serverRows.some(row => row.state === "queued") ? 30000 : 0
        held: !root.online || root.busyIds.length > 0
        reload: done => root.fetch(done)
    }

    Connections {
        target: root.downloads
        ignoreUnknownSignals: true
        function onFetchConfirmed() { root.fetch(null); }
    }

    component Fact: Column {
        id: fact
        property string label: ""
        property string value: ""
        property bool mono: false
        spacing: 2

        DesktopText {
            width: parent.width
            text: fact.label
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            objectName: "factValue"
            width: parent.width
            text: fact.value
            typeRole: DesktopTheme.text.body
            mono: fact.mono
            color: DesktopTheme.color.foreground
            wrapMode: Text.WrapAtWordBoundaryOrAnywhere
            elide: Text.ElideNone
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 24
            topPadding: 24
            bottomPadding: 24
            width: Math.max(0, scroll.availableWidth - 48)
            spacing: 16

            DesktopText {
                width: parent.width
                text: "Downloads"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
            }

            Row {
                width: parent.width
                visible: !root.online
                spacing: 12

                DesktopText {
                    objectName: "downloadsOffline"
                    anchors.verticalCenter: parent.verticalCenter
                    width: Math.min(implicitWidth, parent.width - signInButton.width - parent.spacing)
                    text: "Sign in to see downloads that the server prepares."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }

                DesktopButton {
                    id: signInButton
                    objectName: "downloadsSignIn"
                    anchors.verticalCenter: parent.verticalCenter
                    text: "Sign in"
                    size: "sm"
                    onClicked: root.signInRequested()
                }
            }

            DesktopCard {
                objectName: "downloadAccounts"
                width: parent.width
                visible: root.accountChoice
                title: "Choose an account"

                Column {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        width: parent.width
                        text: "Pick the account whose downloads you want to see on this computer."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        fit: "wrap"
                    }

                    Repeater {
                        model: root.accountChoice ? root.downloads.accounts : []
                        delegate: DesktopButton {
                            readonly property bool chosen: root.accountShown
                                && root.downloads.account.userId === modelData.userId
                                && root.downloads.account.serverOrigin === modelData.serverOrigin
                            objectName: "downloadAccount-" + index
                            width: Math.min(implicitWidth, parent.width)
                            text: modelData.userId + " · " + modelData.serverOrigin
                            variant: chosen ? "secondary" : "outline"
                            onClicked: root.downloads.selectAccount(modelData.serverOrigin, modelData.userId)
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "downloadStorage"
                width: parent.width
                visible: root.accountShown

                Column {
                    width: parent.width
                    spacing: 14

                    Fact {
                        objectName: "downloadFolder"
                        width: parent.width
                        label: "Folder"
                        value: root.downloads ? root.downloads.folder : ""
                        mono: true
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        Fact {
                            objectName: "downloadTotal"
                            width: 120
                            label: "Total size"
                            value: root.downloads ? DownloadText.bytes(root.downloads.totalBytes) : ""
                        }

                        Fact {
                            objectName: "downloadFree"
                            width: 120
                            label: "Free space"
                            value: root.downloads ? DownloadText.bytes(root.downloads.freeBytes) : ""
                        }

                        DesktopButton {
                            objectName: "downloadChangeFolder"
                            text: "Change folder…"
                            onClicked: folderDialog.open()
                        }
                    }
                }
            }

            Flow {
                width: parent.width
                visible: root.online
                spacing: 10

                DesktopComboBox {
                    objectName: "downloadDeviceFilter"
                    width: Math.min(240, parent.width)
                    options: root.deviceOptions
                    value: root.shownDeviceId
                    onOptionSelected: function(value) { root.shownDeviceId = value; }
                }

                DesktopButton {
                    objectName: "downloadRefresh"
                    text: "Refresh"
                    iconName: "refresh"
                    variant: "ghost"
                    onClicked: root.load()
                }
            }

            DesktopErrorState {
                objectName: "downloadsError"
                width: parent.width
                height: Math.max(150, implicitHeight)
                visible: root.listState === "error"
                title: "Could not load your downloads"
                message: root.listError
                onRetryRequested: root.load()
            }

            Repeater {
                model: root.listState === "loading" && root.rows.length === 0 ? 3 : 0
                delegate: DesktopSkeleton {
                    objectName: "downloadSkeleton"
                    width: parent.width
                    height: 92
                    radius: DesktopTheme.radius.lg
                }
            }

            DesktopText {
                objectName: "downloadsEmpty"
                width: parent.width
                visible: root.listState === "ready" && root.rows.length === 0 && (root.accountShown || !root.accountChoice)
                text: root.online ? "No downloads yet. Choose Download in the menu of a movie, an episode or an extra."
                    : root.accountShown ? "This account has no downloads on this computer."
                    : "No account has downloads on this computer."
                typeRole: DesktopTheme.text.body
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }

            Column {
                width: parent.width
                visible: root.rows.length > 0
                spacing: 8

                Repeater {
                    id: rowRepeater
                    model: root.rowIds
                    delegate: DownloadRow {
                        objectName: "download-" + modelData
                        width: parent.width
                        download: root.rowsById[modelData]
                        downloads: root.downloads
                        busy: root.busyIds.indexOf(modelData) >= 0
                        onRequested: function(action) { root.act(download, action); }
                    }
                }
            }

            DesktopCard {
                width: parent.width
                visible: root.online
                title: "Download by video ID"

                Row {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: videoField
                        objectName: "downloadVideoId"
                        width: Math.min(320, parent.width - videoButton.width - 10)
                        placeholderText: "Video ID"
                        onAccepted: root.openByVideoId()
                    }

                    DesktopButton {
                        id: videoButton
                        objectName: "downloadVideoButton"
                        text: "Download…"
                        enabled: videoField.text.trim().length > 0
                        onClicked: root.openByVideoId()
                    }
                }
            }
        }
    }

    DownloadDialog {
        id: downloadDialog
        requests: client
        onStarted: function(row) { root.adopt(row); }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "downloadDeleteDialog"
        title: root.cancelling ? "Cancel this download?" : "Delete this download?"
        message: root.deleteMessage(root.deleteTarget)
        confirmText: root.cancelling ? "Cancel download" : "Delete"
        cancelText: "Keep it"
        danger: true
        // The download may have gone on while the dialog was open.
        onAccepted: root.deleteDownload(root.rowsById[root.deleteTarget.id])
    }

    FolderDialog {
        id: folderDialog
        objectName: "downloadFolderDialog"
        title: "Choose the downloads folder"
        onAccepted: root.downloads.setFolder(folderDialog.selectedFolder)
    }
}
