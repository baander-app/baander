import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Libraries tab: lists configured libraries, validates new paths and edits, scans one or all
 * libraries, deletes libraries and opens a library's detail route.
 */
FocusScope {
    id: root
    property var api: null
    property var auth: null
    property var router: null

    property var libraries: []
    property bool loading: false
    property string errorText: ""
    property string actionError: ""
    property string noticeText: ""

    property string createName: ""
    property string createPath: ""
    property string createType: "music"
    property string createSlug: ""
    property bool createBusy: false
    property string createError: ""
    property bool validatingPath: false
    property var pathResult: null

    property var editTarget: null
    property string editName: ""
    property string editSortOrder: "0"
    property bool editBusy: false
    property string editError: ""
    property bool editUnavailable: false

    property var scanTarget: null
    property bool scanRescan: false
    property bool scanBusy: false
    property string scanError: ""

    property var deleteTarget: null
    property bool deleteBusy: false
    property string deleteError: ""

    readonly property bool anyScanning: {
        for (let i = 0; i < libraries.length; ++i) {
            if (libraries[i] && libraries[i].scanStatus === "scanning") return true
        }
        return false
    }

    property alias createDialog: createDialog
    property alias editDialog: editDialog
    property alias scanDialog: scanDialog
    property alias deleteDialog: deleteDialog
    property alias addButton: addLibraryButton
    property alias scanAllButton: scanAllButton
    property alias libraryRepeater: libraryRepeater

    signal openLibraryRequested(string publicId)

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function formatRelativeTime(iso) {
        if (!iso) return "Never";
        const then = new Date(iso);
        if (isNaN(then.getTime())) return String(iso);
        const diffMins = Math.floor((Date.now() - then.getTime()) / 60000);
        if (diffMins < 1) return "Just now";
        if (diffMins < 60) return diffMins + "m ago";
        const diffHours = Math.floor(diffMins / 60);
        if (diffHours < 24) return diffHours + "h ago";
        const diffDays = Math.floor(diffHours / 24);
        if (diffDays < 30) return diffDays + "d ago";
        return then.toLocaleDateString();
    }

    function typeLabel(type) {
        return String(type || "").replace("_", " ");
    }

    function scanLabel(status) {
        if (status === "scanning") return "Scanning";
        if (status === "completed") return "Completed";
        if (status === "failed") return "Failed";
        return "";
    }

    function scanVariant(status) {
        if (status === "scanning") return "info";
        if (status === "completed") return "success";
        if (status === "failed") return "danger";
        return "default";
    }

    function reload() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.get("/api/libraries", function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.errorText = root.apiError(response, "Failed to load libraries.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.libraries = Array.isArray(data) ? data : [];
        });
    }

    function openDetail(publicId) {
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/admin/library/" + encodeURIComponent(String(publicId)));
        } else {
            root.openLibraryRequested(String(publicId));
        }
    }

    function openCreate() {
        root.createName = "";
        root.createPath = "";
        root.createType = "music";
        root.createSlug = "";
        root.createBusy = false;
        root.createError = "";
        root.pathResult = null;
        root.validatingPath = false;
        createDialog.open();
    }

    function validatePath() {
        if (!root.api) return;
        const path = root.createPath.trim();
        if (path.length === 0) {
            root.pathResult = null;
            return;
        }
        root.validatingPath = true;
        root.createError = "";
        root.api.post("/api/libraries/validate-path", { path: path }, function(response) {
            root.validatingPath = false;
            if (!response || !response.ok) {
                root.pathResult = { valid: false, error: root.apiError(response, "Validation request failed"), resolvedPath: null };
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            root.pathResult = {
                valid: result.valid === true,
                error: result.error !== undefined ? result.error : null,
                resolvedPath: result.resolvedPath !== undefined ? result.resolvedPath : null,
                exists: result.exists === true,
                readable: result.readable === true
            };
        });
    }

    function submitCreate() {
        if (root.createBusy) return;
        const name = root.createName.trim();
        const path = root.createPath.trim();
        if (name.length === 0 || path.length === 0) {
            root.createError = "Name and path are required.";
            root.createDialogReopen();
            return;
        }
        if (root.pathResult !== null && root.pathResult.valid !== true) {
            root.createError = "Choose a valid library path before creating the library.";
            root.createDialogReopen();
            return;
        }
        if (!root.api) {
            root.createError = "Administrator API is not available.";
            root.createDialogReopen();
            return;
        }
        const body = { name: name, path: path, type: root.createType };
        if (root.createSlug.trim().length > 0) body.slug = root.createSlug.trim();
        root.createBusy = true;
        root.createError = "";
        root.api.post("/api/libraries", body, function(response) {
            root.createBusy = false;
            if (!response || !response.ok) {
                root.createError = root.apiError(response, "Failed to create library.");
                root.createDialogReopen();
                return;
            }
            createDialog.close();
            root.noticeText = "Library created.";
            root.actionError = "";
            root.reload();
        });
    }

    function createDialogReopen() {
        Qt.callLater(function() { if (!createDialog.opened) createDialog.open(); });
    }

    function openEdit(library) {
        if (!library) return;
        root.editTarget = library;
        root.editName = String(library.name || "");
        root.editSortOrder = String(library.sortOrder !== undefined && library.sortOrder !== null ? library.sortOrder : 0);
        root.editBusy = false;
        root.editError = "";
        root.editUnavailable = false;
        editDialog.open();
        if (root.api && library.publicId) {
            root.api.get("/api/libraries/" + encodeURIComponent(String(library.publicId)), function(response) {
                if (!response || !response.ok) {
                    if (response && (response.status === 403 || response.status === 404)) {
                        root.editUnavailable = true;
                        root.editError = "This library is unavailable. Your edits are retained.";
                        root.editDialogReopen();
                    }
                    return;
                }
                const fresh = response.data && response.data.data ? response.data.data : null;
                if (fresh) {
                    root.editTarget = fresh;
                    root.editName = String(fresh.name || "");
                    root.editSortOrder = String(fresh.sortOrder !== undefined && fresh.sortOrder !== null ? fresh.sortOrder : 0);
                }
            });
        }
    }

    function editDialogReopen() {
        Qt.callLater(function() { if (!editDialog.opened) editDialog.open(); });
    }

    function submitEdit() {
        if (root.editBusy || !root.editTarget) return;
        const name = root.editName.trim();
        const orderNumber = Number(root.editSortOrder);
        if (name.length === 0) {
            root.editError = "Name is required.";
            root.editDialogReopen();
            return;
        }
        if (!isFinite(orderNumber) || Math.floor(orderNumber) !== orderNumber) {
            root.editError = "Sort order must be a whole number.";
            root.editDialogReopen();
            return;
        }
        if (!root.api) {
            root.editError = "Administrator API is not available.";
            root.editDialogReopen();
            return;
        }
        root.editBusy = true;
        root.editError = "";
        root.api.patch("/api/libraries/" + encodeURIComponent(String(root.editTarget.publicId)), {
            name: name,
            sortOrder: orderNumber
        }, function(response) {
            root.editBusy = false;
            if (!response || !response.ok) {
                root.editError = root.apiError(response, "Failed to update library.");
                root.editDialogReopen();
                return;
            }
            editDialog.close();
            root.noticeText = "Library updated.";
            root.actionError = "";
            root.reload();
        });
    }

    function openScan(library) {
        if (!library) return;
        root.scanTarget = library;
        root.scanRescan = false;
        root.scanBusy = false;
        root.scanError = "";
        scanDialog.open();
    }

    function scanDialogReopen() {
        Qt.callLater(function() { if (!scanDialog.opened) scanDialog.open(); });
    }

    function submitScan() {
        if (root.scanBusy || !root.scanTarget) return;
        if (!root.api) {
            root.scanError = "Administrator API is not available.";
            root.scanDialogReopen();
            return;
        }
        const target = root.scanTarget;
        root.scanBusy = true;
        root.scanError = "";
        root.api.post("/api/libraries/" + encodeURIComponent(String(target.publicId)) + "/scan", {
            rescan: root.scanRescan === true
        }, function(response) {
            root.scanBusy = false;
            if (!response || !response.ok) {
                root.scanError = root.apiError(response, "Failed to scan library.");
                root.scanDialogReopen();
                return;
            }
            scanDialog.close();
            root.noticeText = "Scan started for " + String(target.name || "") + (root.scanRescan ? " (rescan)" : "");
            root.actionError = "";
            root.reload();
        });
    }

    function scanAll() {
        if (!root.api) return;
        root.actionError = "";
        root.api.post("/api/libraries/scan-all", {}, function(response) {
            if (!response || !response.ok) {
                root.actionError = root.apiError(response, "Failed to start scan.");
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            const dispatched = result.dispatched !== undefined ? result.dispatched : 0;
            const skipped = result.skipped !== undefined ? result.skipped : 0;
            root.noticeText = "Scan dispatched for " + dispatched + " libraries" +
                (skipped > 0 ? ", " + skipped + " skipped (already scanning)" : "");
            root.reload();
        });
    }

    function openDelete(library) {
        if (!library) return;
        root.deleteTarget = library;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function deleteDialogReopen() {
        Qt.callLater(function() { if (!deleteDialog.opened) deleteDialog.open(); });
    }

    function submitDelete() {
        if (root.deleteBusy || !root.deleteTarget) return;
        if (!root.api) {
            root.deleteError = "Administrator API is not available.";
            root.deleteDialogReopen();
            return;
        }
        root.deleteBusy = true;
        root.deleteError = "";
        root.api.remove("/api/libraries/" + encodeURIComponent(String(root.deleteTarget.publicId)), {}, function(response) {
            root.deleteBusy = false;
            if (!response || !response.ok) {
                root.deleteError = root.apiError(response, "Failed to delete library.");
                root.deleteDialogReopen();
                return;
            }
            deleteDialog.close();
            root.noticeText = "Library deleted.";
            root.actionError = "";
            root.reload();
        });
    }

    Component.onCompleted: reload()

    Item {
        anchors.fill: parent

        Column {
            id: headerColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            spacing: 10

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    id: scanAllButton
                    objectName: "libraryScanAllButton"
                    text: root.anyScanning ? "Scanning..." : "Scan All"
                    size: "sm"
                    variant: "outline"
                    visible: root.libraries.length > 0
                    enabled: !root.anyScanning && root.api !== null
                    onClicked: root.scanAll()
                }

                DesktopButton {
                    id: addLibraryButton
                    objectName: "libraryAddButton"
                    text: "Add Library"
                    iconName: "plus"
                    size: "sm"
                    variant: "primary"
                    onClicked: root.openCreate()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.noticeText.length > 0
                text: root.noticeText
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.actionError.length > 0
                text: root.actionError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        Item {
            id: bodyArea
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.topMargin: headerColumn.height + 10
            anchors.bottom: parent.bottom

            DesktopSkeleton {
                visible: root.loading
                x: 0
                y: 0
                width: parent.width
                height: 72
            }

            DesktopErrorState {
                objectName: "libraryListErrorState"
                anchors.fill: parent
                visible: !root.loading && root.errorText.length > 0
                title: "Failed to load libraries"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                objectName: "libraryListEmptyState"
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.libraries.length === 0
                title: "No libraries configured."
                description: "Add a library to start scanning your media collection."
                actionText: "Add Library"
                onActionActivated: root.openCreate()
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.libraries.length > 0
                clip: true

                Column {
                    width: parent.width
                    spacing: 10
                    topPadding: 4
                    bottomPadding: 24

                    Repeater {
                        id: libraryRepeater
                        model: root.libraries
                        delegate: Rectangle {
                            readonly property var library: modelData
                            width: parent.width
                            height: cardColumn.implicitHeight + 28
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: cardColumn
                                x: 14
                                y: 14
                                width: parent.width - 28
                                spacing: 8

                                RowLayout {
                                    width: parent.width
                                    spacing: 8

                                    Column {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 0
                                        spacing: 2

                                        RowLayout {
                                            width: parent.width
                                            spacing: 8

                                            DesktopText {
                                                Layout.fillWidth: true
                                                Layout.minimumWidth: 0
                                                text: String(library.name || "")
                                                typeRole: DesktopTheme.text.body
                                                color: DesktopTheme.color.foreground
                                                elide: Text.ElideRight
                                            }

                                            DesktopBadge {
                                                Layout.alignment: Qt.AlignVCenter
                                                visible: library.scanStatus !== null && library.scanStatus !== undefined
                                                text: root.scanLabel(library.scanStatus)
                                                variant: root.scanVariant(library.scanStatus)
                                            }
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: String(library.path || "")
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideMiddle
                                        }
                                    }

                                    DesktopBadge {
                                        id: typeBadge
                                        Layout.alignment: Qt.AlignTop
                                        text: root.typeLabel(library.type)
                                        variant: "outline"
                                    }
                                }

                                RowLayout {
                                    width: parent.width
                                    spacing: 8

                                    DesktopText {
                                        id: lastScanText
                                        text: "Last scan: " + root.formatRelativeTime(library.lastScan)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 20
                                        horizontalAlignment: Text.AlignRight
                                        text: "/" + String(library.slug || "")
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }

                                Flow {
                                    width: parent.width
                                    spacing: 8

                                    DesktopButton {
                                        objectName: "libraryScanButton-" + String(library.publicId)
                                        text: library.scanStatus === "scanning" ? "Scanning..." : "Scan"
                                        size: "sm"
                                        variant: "secondary"
                                        enabled: library.scanStatus !== "scanning"
                                        onClicked: root.openScan(library)
                                    }

                                    DesktopButton {
                                        objectName: "libraryDetailButton-" + String(library.publicId)
                                        text: "Detail"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openDetail(library.publicId)
                                    }

                                    DesktopButton {
                                        objectName: "libraryEditButton-" + String(library.publicId)
                                        text: "Edit"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openEdit(library)
                                    }

                                    DesktopButton {
                                        objectName: "libraryDeleteButton-" + String(library.publicId)
                                        text: "Delete"
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.openDelete(library)
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: createDialog
        objectName: "createLibraryDialog"
        title: "Add Library"
        message: "Create a new media library by pointing to a filesystem path."
        confirmText: root.createBusy ? "Creating..." : "Create"
        danger: false

        Binding {
            target: createDialog.confirmButton
            property: "enabled"
            value: !root.createBusy && root.createName.trim().length > 0 && root.createPath.trim().length > 0
                && (root.pathResult === null || root.pathResult.valid === true)
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.createError.length > 0
                    text: root.createError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    id: createNameField
                    objectName: "createLibraryNameField"
                    width: parent.width
                    label: "Name"
                    placeholderText: "My Music"
                    text: root.createName
                    onTextChanged: if (text !== root.createName) root.createName = text
                }

                DesktopTextField {
                    id: createPathField
                    objectName: "createLibraryPathField"
                    width: parent.width
                    label: "Path"
                    placeholderText: "/mnt/media/music"
                    text: root.createPath
                    onTextChanged: {
                        if (text !== root.createPath) {
                            root.createPath = text;
                            root.pathResult = null;
                        }
                    }
                }

                Row {
                    width: parent.width
                    spacing: 8

                    DesktopButton {
                        id: validatePathButton
                        objectName: "libraryValidatePathButton"
                        text: root.validatingPath ? "Checking..." : "Validate path"
                        size: "sm"
                        variant: "outline"
                        enabled: !root.validatingPath && root.createPath.trim().length > 0
                        onClicked: root.validatePath()
                    }

                    DesktopText {
                        width: parent.width - validatePathButton.width - 8
                        text: {
                            if (root.validatingPath) return "Checking...";
                            if (root.pathResult === null) return "";
                            if (root.pathResult.valid) return "Resolved: " + String(root.pathResult.resolvedPath || "");
                            return String(root.pathResult.error || "Invalid path");
                        }
                        typeRole: DesktopTheme.text.caption
                        color: root.pathResult !== null && root.pathResult.valid === true
                            ? DesktopTheme.color.success : DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                DesktopComboBox {
                    objectName: "createLibraryTypeField"
                    width: parent.width
                    label: "Type"
                    options: [
                        { label: "Music", value: "music" },
                        { label: "Podcast", value: "podcast" },
                        { label: "Audiobook", value: "audiobook" },
                        { label: "Movie", value: "movie" },
                        { label: "TV Show", value: "tv_show" }
                    ]
                    value: root.createType
                    onOptionSelected: function(optionValue) { root.createType = optionValue }
                }

                DesktopTextField {
                    id: createSlugField
                    objectName: "createLibrarySlugField"
                    width: parent.width
                    label: "Slug (optional)"
                    placeholderText: "auto-generated from name"
                    text: root.createSlug
                    onTextChanged: if (text !== root.createSlug) root.createSlug = text
                }
            }
        }

        onAccepted: root.submitCreate()
    }

    DesktopDialog {
        id: editDialog
        objectName: "editLibraryDialog"
        title: "Edit Library"
        message: "Update the library name and sort order."
        confirmText: root.editBusy ? "Saving..." : "Save"
        danger: false

        Binding {
            target: editDialog.confirmButton
            property: "enabled"
            value: !root.editBusy && root.editName.trim().length > 0
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.editError.length > 0
                    text: root.editError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    id: editNameField
                    objectName: "editLibraryNameField"
                    width: parent.width
                    label: "Name"
                    text: root.editName
                    onTextChanged: if (text !== root.editName) root.editName = text
                }

                DesktopTextField {
                    id: editSortOrderField
                    objectName: "editLibrarySortOrderField"
                    width: parent.width
                    label: "Sort Order"
                    text: root.editSortOrder
                    onTextChanged: if (text !== root.editSortOrder) root.editSortOrder = text
                }

                Column {
                    width: parent.width
                    spacing: 3
                    visible: !root.editUnavailable && root.editTarget !== null

                    DesktopText {
                        width: parent.width
                        text: "Slug: /" + String(root.editTarget ? root.editTarget.slug : "")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                    DesktopText {
                        width: parent.width
                        text: "Path: " + String(root.editTarget ? (root.editTarget.path || "") : "")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideMiddle
                    }
                    DesktopText {
                        width: parent.width
                        text: "Type: " + root.typeLabel(root.editTarget ? root.editTarget.type : "")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }
        }

        onAccepted: root.submitEdit()
    }

    DesktopDialog {
        id: scanDialog
        objectName: "scanLibraryDialog"
        title: "Scan Library"
        message: "Start a scan for " + String(root.scanTarget ? root.scanTarget.name : "") + "."
        confirmText: root.scanBusy ? "Scanning..." : "Start Scan"
        danger: false

        Binding {
            target: scanDialog.confirmButton
            property: "enabled"
            value: !root.scanBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.scanError.length > 0
                    text: root.scanError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopCheckBox {
                    id: scanRescanCheck
                    objectName: "scanRescanCheck"
                    width: parent.width
                    text: "Rescan all files"
                    checked: root.scanRescan
                    onToggled: function(checked) { root.scanRescan = checked }
                }

                DesktopText {
                    width: parent.width
                    text: "Re-read metadata from all files and update existing songs. Use this when new metadata fields have been added."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }

        onAccepted: root.submitScan()
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "deleteLibraryDialog"
        title: "Delete Library"
        message: "Are you sure you want to delete " + String(root.deleteTarget ? root.deleteTarget.name : "")
            + "? This will also remove all associated albums and songs. This action cannot be undone."
        confirmText: root.deleteBusy ? "Deleting..." : "Delete"
        danger: true

        Binding {
            target: deleteDialog.confirmButton
            property: "enabled"
            value: !root.deleteBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.deleteError.length > 0
                text: root.deleteError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitDelete()
    }
}
