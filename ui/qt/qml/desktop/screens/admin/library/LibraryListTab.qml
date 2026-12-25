import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../security"

/**
 * Libraries tab: lists configured libraries, validates new paths and edits, scans one or all
 * libraries, deletes libraries and opens a library's detail route.
 */
FocusScope {
    id: root
    property var client: null
    property var router: null

    readonly property var libraries: librariesRead.rows
    readonly property bool loading: librariesRead.loading
    readonly property string errorText: librariesRead.errorMessage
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

    readonly property bool anyScanning: root.libraries.some(library => library.scanning)

    property alias createDialog: createDialog
    property alias editDialog: editDialog
    property alias scanDialog: scanDialog
    property alias deleteDialog: deleteDialog
    property alias addButton: addLibraryButton
    property alias scanAllButton: scanAllButton
    property alias libraryRepeater: libraryRepeater

    signal openLibraryRequested(string publicId)

    function formatRelativeTime(iso) {
        return iso ? DesktopRelativeTime.format(iso) : "Never";
    }

    function scanVariant(status) {
        if (status === "scanning") return "info";
        if (status === "completed") return "success";
        if (status === "failed") return "danger";
        return "default";
    }

    ClientRead {
        id: librariesRead
        client: root.client
        name: "admin.libraries"
        held: root.createBusy || root.editBusy || root.scanBusy || root.deleteBusy
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: libraryRows; items: root.libraries }

    function reload() { librariesRead.retry(); }

    function succeeded(notice) {
        root.noticeText = notice;
        root.actionError = "";
        librariesRead.refresh();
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
        const path = root.createPath;
        if (path.trim().length === 0) {
            root.pathResult = null;
            return;
        }
        root.validatingPath = true;
        root.createError = "";
        actions.call("libraries.checkPath", { path: path }, function(answer) {
            root.validatingPath = false;
            root.pathResult = { valid: answer.ok, error: answer.error, resolvedPath: answer.ok ? answer.value.resolvedPath : null };
        });
    }

    function submitCreate() {
        if (root.pathResult !== null && !root.pathResult.valid) {
            root.createError = "Choose a valid library path before creating the library.";
            actions.reopen(createDialog);
            return;
        }
        actions.run(createDialog, "create", "libraries.create", {
            name: root.createName, path: root.createPath, type: root.createType, slug: root.createSlug
        }, () => root.succeeded("Library created."));
    }

    function openEdit(library) {
        if (!library) return;
        root.editTarget = library;
        root.takeDraft({ library: library });
        root.editBusy = false;
        root.editError = "";
        root.editUnavailable = false;
        editDialog.open();
        actions.call("admin.library", { id: library.publicId }, function(answer) {
            if (!root.editTarget || root.editTarget.publicId !== library.publicId) return;
            if (answer.ok) {
                root.takeDraft({ library: root.editTarget, fresh: answer.value.value, name: root.editName, sortOrder: root.editSortOrder });
                root.editTarget = answer.value.value;
            } else if (answer.status === 403 || answer.status === 404) {
                root.editUnavailable = true;
                root.editError = "This library is unavailable. Your edits are retained.";
            }
        });
    }

    function takeDraft(draft) {
        actions.call("libraries.draft", draft, function(answer) {
            if (!answer.ok) return;
            root.editName = answer.value.name;
            root.editSortOrder = answer.value.sortOrder;
        });
    }

    function submitEdit() {
        if (!root.editTarget) return;
        actions.run(editDialog, "edit", "libraries.update", {
            id: root.editTarget.publicId, name: root.editName, sortOrder: root.editSortOrder
        }, () => root.succeeded("Library updated."));
    }

    function openScan(library) {
        if (!library) return;
        root.scanTarget = library;
        root.scanRescan = false;
        root.scanBusy = false;
        root.scanError = "";
        scanDialog.open();
    }

    function submitScan() {
        if (!root.scanTarget) return;
        const notice = "Scan started for " + root.scanTarget.name + (root.scanRescan ? " (rescan)" : "");
        actions.run(scanDialog, "scan", "libraries.scan", { id: root.scanTarget.publicId, rescan: root.scanRescan },
                    () => root.succeeded(notice));
    }

    function scanAll() {
        root.actionError = "";
        actions.call("libraries.scanAll", {}, function(answer) {
            if (answer.ok) root.succeeded(answer.value.message);
            else root.actionError = answer.error;
        });
    }

    function openDelete(library) {
        if (!library) return;
        root.deleteTarget = library;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function submitDelete() {
        if (!root.deleteTarget) return;
        actions.run(deleteDialog, "delete", "libraries.delete", { id: root.deleteTarget.publicId }, () => root.succeeded("Library deleted."));
    }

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
                    enabled: !root.anyScanning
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
                        model: libraryRows
                        delegate: Rectangle {
                            readonly property var library: JSON.parse(model.json)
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
                                                text: library.scanLabel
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
                                        text: library.typeLabel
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
                                        text: library.scanning ? "Scanning..." : "Scan"
                                        Accessible.name: text + ": " + String(library.name || "")
                                        size: "sm"
                                        variant: "secondary"
                                        enabled: !library.scanning
                                        onClicked: root.openScan(library)
                                    }

                                    DesktopButton {
                                        objectName: "libraryDetailButton-" + String(library.publicId)
                                        text: "Detail"
                                        Accessible.name: text + ": " + String(library.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openDetail(library.publicId)
                                    }

                                    DesktopButton {
                                        objectName: "libraryEditButton-" + String(library.publicId)
                                        text: "Edit"
                                        Accessible.name: text + ": " + String(library.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openEdit(library)
                                    }

                                    DesktopButton {
                                        objectName: "libraryDeleteButton-" + String(library.publicId)
                                        text: "Delete"
                                        Accessible.name: text + ": " + String(library.name || "")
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
                            return root.pathResult.error;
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
                        { label: "Podcast (not scanned yet)", value: "podcast" },
                        { label: "Audiobook (not scanned yet)", value: "audiobook" },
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
                        text: "Type: " + (root.editTarget ? root.editTarget.typeLabel : "")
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
