import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "library"

/** Single library detail: statistics, metadata, scan/delete actions, video matching and intro analysis. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "admin.libraryDetail"
    property string title: "Library Detail"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    property var library: null
    property bool loading: false
    property string errorText: ""
    property var stats: null
    property bool statsLoading: false
    property string statsError: ""
    property string noticeText: ""
    property string actionError: ""
    property bool scanBusy: false
    property bool scanRescan: false
    property string scanError: ""
    property bool deleteBusy: false
    property string deleteError: ""

    readonly property string libraryId: {
        if (!root.params) return "";
        if (root.params.id !== undefined) return String(root.params.id);
        if (root.params.publicId !== undefined) return String(root.params.publicId);
        return "";
    }

    readonly property bool isAdmin: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            const role = String(roles[i]);
            if (role === "ROLE_ADMIN" || role === "ROLE_SUPER_ADMIN") return true;
        }
        if (typeof root.auth.hasRole === "function") {
            return root.auth.hasRole("ROLE_ADMIN") === true || root.auth.hasRole("ROLE_SUPER_ADMIN") === true;
        }
        return false;
    }

    property alias backButton: backButton
    property alias scanButton: scanButton
    property alias deleteButton: deleteButton
    property alias scanDialog: scanDialog
    property alias deleteDialog: deleteDialog
    property alias videoSettingsPanel: videoSettingsPanel
    property alias introAnalysisPanel: introAnalysisPanel

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function formatRelativeTime(iso) {
        if (!iso) return "Never";
        const date = new Date(iso);
        if (isNaN(date.getTime())) return String(iso);
        const diffMins = Math.floor((Date.now() - date.getTime()) / 60000);
        if (diffMins < 1) return "Just now";
        if (diffMins < 60) return diffMins + "m ago";
        const diffHours = Math.floor(diffMins / 60);
        if (diffHours < 24) return diffHours + "h ago";
        const diffDays = Math.floor(diffHours / 24);
        if (diffDays < 30) return diffDays + "d ago";
        return date.toLocaleDateString();
    }

    function formatDate(iso) {
        if (!iso) return "—";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleDateString();
    }

    function formatNumber(value) {
        const number = Number(value || 0);
        if (!isFinite(number)) return String(value);
        return String(Math.trunc(number)).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
    }

    function formatFileSize(bytes) {
        const value = Number(bytes || 0);
        if (value === 0) return "0 B";
        const units = ["B", "KB", "MB", "GB", "TB"];
        const index = Math.min(units.length - 1, Math.floor(Math.log(value) / Math.log(1024)));
        const size = value / Math.pow(1024, index);
        return size.toFixed(index === 0 ? 0 : 1) + " " + units[index];
    }

    function formatDuration(seconds) {
        const value = Number(seconds || 0);
        if (value === 0) return "0s";
        const days = Math.floor(value / 86400);
        const hours = Math.floor((value % 86400) / 3600);
        const mins = Math.floor((value % 3600) / 60);
        if (days > 0) return days + "d " + hours + "h";
        if (hours > 0) return hours + "h " + mins + "m";
        return mins + "m";
    }

    function typeLabel(type) {
        return String(type || "").replace("_", " ");
    }

    function load() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        if (root.libraryId.length === 0) {
            root.errorText = "Library not found.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.get("/api/libraries/" + encodeURIComponent(root.libraryId), function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.library = null;
                root.errorText = root.apiError(response, "Library not found.");
                return;
            }
            root.library = response.data && response.data.data ? response.data.data : null;
            if (!root.library) root.errorText = "Library not found.";
        });
        root.statsLoading = true;
        root.statsError = "";
        root.api.get("/api/libraries/" + encodeURIComponent(root.libraryId) + "/stats", function(response) {
            root.statsLoading = false;
            if (!response || !response.ok) {
                root.stats = null;
                root.statsError = root.apiError(response, "No stats available yet.");
                return;
            }
            root.stats = response.data && response.data.data ? response.data.data : null;
        });
    }

    function backToLibraries() {
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/admin/library");
        } else {
            root.backRequested();
        }
    }

    signal backRequested()

    function openScan() {
        if (!root.library) return;
        root.scanRescan = false;
        root.scanBusy = false;
        root.scanError = "";
        scanDialog.open();
    }

    function reopenScan() {
        Qt.callLater(function() { if (!scanDialog.opened) scanDialog.open(); });
    }

    function submitScan() {
        if (root.scanBusy || !root.library) return;
        if (!root.api) {
            root.scanError = "Administrator API is not available.";
            root.reopenScan();
            return;
        }
        root.scanBusy = true;
        root.scanError = "";
        const rescan = root.scanRescan === true;
        root.api.post("/api/libraries/" + encodeURIComponent(String(root.library.publicId)) + "/scan", {
            rescan: rescan
        }, function(response) {
            root.scanBusy = false;
            if (!response || !response.ok) {
                root.scanError = root.apiError(response, "Failed to start scan.");
                root.reopenScan();
                return;
            }
            scanDialog.close();
            root.noticeText = "Scan started" + (rescan ? " (rescan)" : "");
            root.actionError = "";
            root.load();
        });
    }

    function openDelete() {
        if (!root.library) return;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function reopenDelete() {
        Qt.callLater(function() { if (!deleteDialog.opened) deleteDialog.open(); });
    }

    function submitDelete() {
        if (root.deleteBusy || !root.library) return;
        if (!root.api) {
            root.deleteError = "Administrator API is not available.";
            root.reopenDelete();
            return;
        }
        root.deleteBusy = true;
        root.deleteError = "";
        root.api.remove("/api/libraries/" + encodeURIComponent(String(root.library.publicId)), {}, function(response) {
            root.deleteBusy = false;
            if (!response || !response.ok) {
                root.deleteError = root.apiError(response, "Failed to delete library.");
                root.reopenDelete();
                return;
            }
            deleteDialog.close();
            root.backToLibraries();
        });
    }

    Component.onCompleted: if (root.isAdmin && root.api !== null && root.libraryId.length > 0) load()

    anchors.fill: parent
    focus: true

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background

        DesktopEmptyState {
            anchors.fill: parent
            visible: !root.isAdmin
            title: "Administrator access required"
            description: "This page is only available to administrator accounts."
            iconName: "admin"
        }

        DesktopErrorState {
            anchors.fill: parent
            visible: root.isAdmin && root.api === null
            title: "Administrator API is not available"
            message: "The desktop session is not connected to a server."
            retryText: ""
        }

        Column {
            anchors.fill: parent
            visible: root.isAdmin && root.api !== null

            Item {
                width: parent.width
                height: 72

                RowLayout {
                    x: 24
                    width: parent.width - 48
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 12

                    DesktopButton {
                        id: backButton
                        objectName: "libraryDetailBackButton"
                        Layout.alignment: Qt.AlignVCenter
                        text: "Back"
                        iconName: "chevron-left"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.backToLibraries()
                    }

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
                                text: root.library ? String(root.library.name || "") : "Library"
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            DesktopBadge {
                                Layout.alignment: Qt.AlignVCenter
                                visible: root.library !== null && root.library.scanStatus !== null && root.library.scanStatus !== undefined
                                text: root.library ? String(root.library.scanStatus || "") : ""
                                variant: root.library && root.library.scanStatus === "completed" ? "success"
                                    : (root.library && root.library.scanStatus === "failed" ? "danger"
                                    : (root.library && root.library.scanStatus === "scanning" ? "info" : "default"))
                            }
                        }

                        DesktopText {
                            width: parent.width
                            text: root.library ? String(root.library.path || "") : ""
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideMiddle
                        }
                    }

                    Row {
                        id: actionRow
                        Layout.alignment: Qt.AlignVCenter
                        spacing: 8

                        DesktopButton {
                            id: scanButton
                            objectName: "libraryDetailScanButton"
                            text: root.library && root.library.scanStatus === "scanning" ? "Scanning..." : "Scan Now"
                            size: "sm"
                            variant: "primary"
                            enabled: root.library !== null && root.library.scanStatus !== "scanning"
                            onClicked: root.openScan()
                        }

                        DesktopButton {
                            id: deleteButton
                            objectName: "libraryDetailDeleteButton"
                            text: "Delete"
                            size: "sm"
                            variant: "outline"
                            enabled: root.library !== null
                            onClicked: root.openDelete()
                        }
                    }
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            DesktopSkeleton {
                visible: root.loading
                x: 24
                y: 18
                width: parent.width - 48
                height: 120
            }

            DesktopErrorState {
                visible: !root.loading && root.errorText.length > 0
                width: parent.width
                height: parent.height - 74
                title: "Library not found"
                message: root.errorText + " The library you're looking for doesn't exist."
                retryText: "Back to Libraries"
                onRetryRequested: root.backToLibraries()
            }

            DesktopScrollArea {
                visible: !root.loading && root.errorText.length === 0 && root.library !== null
                width: parent.width
                height: parent.height - 74

                Column {
                    width: parent.width
                    spacing: 14
                    topPadding: 14
                    bottomPadding: 28

                    Column {
                        x: 24
                        width: parent.width - 48
                        spacing: 8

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

                    Column {
                        x: 24
                        width: parent.width - 48
                        spacing: 8

                        DesktopText {
                            text: "Statistics"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopSkeleton {
                            visible: root.statsLoading
                            width: parent.width
                            height: 64
                        }

                        Row {
                            spacing: 8
                            visible: !root.statsLoading && root.statsError.length > 0 && root.stats === null
                            DesktopText {
                                text: root.statsError
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }
                            DesktopButton {
                                text: "Retry stats"
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.load()
                            }
                        }

                        DesktopText {
                            visible: !root.statsLoading && root.statsError.length === 0 && root.stats === null
                            text: "No stats available yet. Run a scan first."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        GridLayout {
                            width: parent.width
                            columns: width >= 640 ? 6 : (width >= 420 ? 3 : 2)
                            columnSpacing: 8
                            rowSpacing: 8
                            visible: !root.statsLoading && root.stats !== null

                            Repeater {
                                model: root.stats === null ? [] : [
                                    { label: "Songs", value: root.stats.songs },
                                    { label: "Albums", value: root.stats.albums },
                                    { label: "Artists", value: root.stats.artists },
                                    { label: "Genres", value: root.stats.genres },
                                    { label: "Total Size", value: root.formatFileSize(root.stats.totalSize) },
                                    { label: "Duration", value: root.formatDuration(root.stats.totalDuration) }
                                ]
                                delegate: Rectangle {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 90
                                    height: Math.max(64, statColumn.implicitHeight + 16)
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.card
                                    border.color: DesktopTheme.color.border
                                    border.width: 1

                                    Column {
                                        id: statColumn
                                        x: 10
                                        y: 8
                                        width: parent.width - 20
                                        spacing: 4
                                        DesktopText {
                                            width: parent.width
                                            text: String(modelData.label)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                        DesktopText {
                                            width: parent.width
                                            text: typeof modelData.value === "number"
                                                ? root.formatNumber(modelData.value) : String(modelData.value)
                                            typeRole: DesktopTheme.text.body
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                    }
                                }
                            }
                        }
                    }

                    Column {
                        x: 24
                        width: parent.width - 48
                        spacing: 8

                        DesktopText {
                            text: "Details"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }

                        Row {
                            width: parent.width
                            spacing: 8

                            Repeater {
                                model: [
                                    { label: "Slug", value: root.library ? "/" + String(root.library.slug || "") : "" },
                                    { label: "Type", value: root.typeLabel(root.library ? root.library.type : "") },
                                    { label: "Sort Order", value: root.library ? String(root.library.sortOrder) : "" }
                                ]
                                delegate: Rectangle {
                                    width: (parent.width - 16) / 3
                                    height: 56
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.card
                                    border.color: DesktopTheme.color.border
                                    border.width: 1
                                    Column {
                                        x: 10
                                        y: 8
                                        spacing: 3
                                        DesktopText {
                                            text: String(modelData.label)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                        }
                                        DesktopText {
                                            width: parent.parent.width - 20
                                            text: String(modelData.value)
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                    }
                                }
                            }
                        }

                        Row {
                            width: parent.width
                            spacing: 8

                            Repeater {
                                model: [
                                    { label: "Last Scan", value: root.formatRelativeTime(root.library ? root.library.lastScan : null) },
                                    { label: "Created", value: root.formatDate(root.library ? root.library.createdAt : null) },
                                    { label: "Updated", value: root.formatDate(root.library ? root.library.updatedAt : null) }
                                ]
                                delegate: Rectangle {
                                    width: (parent.width - 16) / 3
                                    height: 56
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.card
                                    border.color: DesktopTheme.color.border
                                    border.width: 1
                                    Column {
                                        x: 10
                                        y: 8
                                        spacing: 3
                                        DesktopText {
                                            text: String(modelData.label)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                        }
                                        DesktopText {
                                            width: parent.parent.width - 20
                                            text: String(modelData.value)
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                    }
                                }
                            }
                        }
                    }

                    VideoLibrarySettingsPanel {
                        id: videoSettingsPanel
                        objectName: "videoLibrarySettingsPanel"
                        x: 24
                        width: parent.width - 48
                        api: root.api
                        auth: root.auth
                        libraryId: root.library ? String(root.library.publicId || "") : ""
                        libraryType: root.library ? String(root.library.type || "") : ""
                    }

                    IntroAnalysisPanel {
                        id: introAnalysisPanel
                        objectName: "introAnalysisPanel"
                        x: 24
                        width: parent.width - 48
                        api: root.api
                        auth: root.auth
                        libraryId: root.library ? String(root.library.publicId || "") : ""
                        libraryType: root.library ? String(root.library.type || "") : ""
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: scanDialog
        objectName: "libraryDetailScanDialog"
        title: "Scan Library"
        message: "Start a scan for " + String(root.library ? root.library.name : "") + "."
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
                    objectName: "libraryDetailScanRescanCheck"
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
        objectName: "libraryDetailDeleteDialog"
        title: "Delete Library"
        message: "Are you sure you want to delete " + String(root.library ? root.library.name : "")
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
