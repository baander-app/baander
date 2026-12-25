import QtQuick
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The member's downloads: those of the server joined with the files on this computer, the downloads
 * folder and its space. Signed out, or with the server unreachable, the files here stay listed and
 * play; when several accounts have files here, a signed-out page asks whose to show.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "downloads"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    /** The files of this computer, for what concerns no server. */
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null

    /** `loading`, `ready` or `error`; an error keeps the rows that were read before. */
    readonly property string listState: list.loading ? "loading" : list.errorMessage.length > 0 ? "error" : "ready"
    /** The device whose downloads are listed; empty for all of them. */
    property string shownDeviceId: ""
    property var deleteTarget: null
    readonly property bool cancelling: root.deleteTarget !== null && root.deleteTarget.cancels

    readonly property bool online: root.downloads !== null && root.downloads.online
    readonly property bool accountShown: root.downloads !== null && root.downloads.account.userId !== undefined
    readonly property bool accountChoice: !root.online && root.downloads !== null && root.downloads.accounts.length > 1
    // The files here are listed while the first answer is on its way too.
    readonly property var rows: (list.state ? list.state.rows : [])
        .filter(row => root.shownDeviceId.length === 0 || row.deviceId === root.shownDeviceId)
    /** The list's model holds IDs only, so a changed row keeps its delegate and focus. */
    property var rowIds: []
    /** Row data by ID. Rows that have left the list stay here, because their delegates outlive them. */
    property var rowsById: ({})
    readonly property var deviceOptions: [{ label: "All devices", value: "" }].concat(
        (list.state ? list.state.value.devices : []).map(
            device => ({ label: device.name + (device.isThis ? " (this computer)" : ""), value: device.publicId })))
    /** Why a file that was ready could not be fetched by itself. */
    readonly property string problem: list.state ? list.state.value.problem : ""

    readonly property alias dialog: downloadDialog
    readonly property alias deleteDialog: deleteDialog
    readonly property alias rowRepeater: rowRepeater

    signal signInRequested()

    anchors.fill: parent

    onRowsChanged: {
        const byId = Object.assign({}, root.rowsById);
        for (const row of root.rows) byId[row.id] = row;
        root.rowsById = byId;
        const ids = root.rows.map(row => row.id);
        if (ids.join() !== root.rowIds.join()) root.rowIds = ids;
    }
    onProblemChanged: if (root.problem.length > 0) DesktopToasts.error(root.problem)
    Component.onCompleted: if (root.downloads) root.downloads.refresh()

    function focusInitial() { root.forceActiveFocus(); }

    function load() {
        if (root.downloads) root.downloads.refresh();
        list.retry();
    }

    function act(row, action) {
        if (action === "play") root.controller.playDownload(root.downloads.download(row.id));
        else if (action === "pause") root.downloads.pause(row.id);
        else if (action === "reveal") root.downloads.reveal(row.id);
        else if (["fetch", "resume", "retryTransfer"].includes(action)) root.change("downloads.fetch", row.id);
        else if (action === "retry") root.change("downloads.retry", row.id);
        else if (action === "dismiss") root.change("downloads.hide", row.id);
        else if (action === "delete") {
            root.deleteTarget = row;
            deleteDialog.open();
        }
    }

    function change(name, id) {
        actions.call(name, { downloadId: id }, answer => { if (!answer.ok) DesktopToasts.refused(answer); });
    }

    function openByVideoId() {
        const id = videoField.text.trim();
        if (id.length > 0) downloadDialog.openFor({ videoId: id }, "");
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: list
        client: root.client
        name: "downloads.list"
    }

    ClientWatch {
        id: storage
        client: root.client
        name: "downloads.storage"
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
                            variant: "outline"
                            twoState: true
                            checked: chosen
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
                        value: storage.state ? storage.state.folder : ""
                        mono: true
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        Fact {
                            objectName: "downloadTotal"
                            width: 120
                            label: "Total size"
                            value: storage.state ? storage.state.storedText : ""
                        }

                        Fact {
                            objectName: "downloadFree"
                            width: 120
                            label: "Free space"
                            value: storage.state ? storage.state.freeText : ""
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
                    accessibleName: "Device"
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
                message: list.errorMessage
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
                visible: root.listState === "ready" && root.rows.length === 0 && list.complete && (root.accountShown || !root.accountChoice)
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
                        onRequested: function(action) { root.act(download, action); }
                    }
                }
            }

            DesktopText {
                objectName: "downloadsMoreError"
                width: parent.width
                visible: text.length > 0
                text: list.moreError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                fit: "wrap"
            }

            DesktopButton {
                objectName: "downloadsLoadMore"
                visible: !list.complete
                text: list.loadingMore ? "Loading…" : "Load more"
                size: "sm"
                variant: "outline"
                enabled: !list.loadingMore
                onClicked: list.more()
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
        client: root.client
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "downloadDeleteDialog"
        title: root.cancelling ? "Cancel this download?" : "Delete this download?"
        message: root.deleteTarget ? root.deleteTarget.deleteText : ""
        confirmText: root.cancelling ? "Cancel download" : "Delete"
        cancelText: "Keep it"
        danger: true
        onAccepted: root.change("downloads.delete", root.deleteTarget.id)
    }

    FolderDialog {
        id: folderDialog
        objectName: "downloadFolderDialog"
        title: "Choose the downloads folder"
        onAccepted: root.downloads.setFolder(folderDialog.selectedFolder)
    }
}
