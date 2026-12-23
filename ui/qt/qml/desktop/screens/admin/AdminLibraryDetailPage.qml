import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "library"
import "security"

/** Single library detail: statistics, metadata, scan/delete actions, video matching and intro analysis. */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "admin.libraryDetail"
    property string title: "Library Detail"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property var library: libraryRead.value
    readonly property bool loading: libraryRead.loading
    readonly property string errorText: libraryRead.errorMessage
    readonly property var stats: statsRead.value
    readonly property bool statsLoading: statsRead.loading
    readonly property string statsError: statsRead.errorMessage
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

    function formatRelativeTime(iso) {
        return iso ? DesktopRelativeTime.format(iso) : "Never";
    }

    function formatDate(iso) {
        return DesktopRelativeTime.date(iso) || "—";
    }

    ClientRead {
        id: libraryRead
        client: root.client
        active: root.isAdmin && root.libraryId.length > 0
        name: "admin.library"
        parameters: ({ id: root.libraryId })
        // The deletion of this library would answer as "not found" before the page leaves.
        held: root.deleteBusy
    }
    ClientRead {
        id: statsRead
        client: root.client
        active: libraryRead.active
        name: "admin.libraryStats"
        parameters: libraryRead.parameters
        held: root.deleteBusy
    }
    DialogActions { id: actions; client: root.client; page: root }

    function load() {
        libraryRead.retry();
        statsRead.retry();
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

    function submitScan() {
        if (!root.library) return;
        const notice = "Scan started" + (root.scanRescan ? " (rescan)" : "");
        actions.run(scanDialog, "scan", "libraries.scan", { id: root.library.publicId, rescan: root.scanRescan }, function() {
            root.noticeText = notice;
            root.actionError = "";
            libraryRead.refresh();
        });
    }

    function openDelete() {
        if (!root.library) return;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function submitDelete() {
        if (!root.library) return;
        actions.run(deleteDialog, "delete", "libraries.delete", { id: root.library.publicId }, () => root.backToLibraries());
    }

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
            visible: root.isAdmin && root.client === null
            title: "Administrator API is not available"
            message: "The desktop session is not connected to a server."
            retryText: ""
        }

        Column {
            anchors.fill: parent
            visible: root.isAdmin && root.client !== null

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
                            text: root.library && root.library.scanning ? "Scanning..." : "Scan Now"
                            size: "sm"
                            variant: "primary"
                            enabled: root.library !== null && !root.library.scanning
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
                title: libraryRead.notFound ? "Library not found" : "Could not load this library"
                message: root.errorText
                retryText: libraryRead.notFound ? "Back to Libraries" : "Retry"
                onRetryRequested: {
                    if (libraryRead.notFound) root.backToLibraries();
                    else root.load();
                }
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
                                onClicked: statsRead.retry()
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
                                model: root.stats === null ? [] : root.stats.facts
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
                                            text: String(modelData.value)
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
                                    { label: "Type", value: root.library ? root.library.typeLabel : "" },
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
                        client: root.client
                        auth: root.auth
                        libraryId: root.library && root.library.matched ? root.library.publicId : ""
                    }

                    IntroAnalysisPanel {
                        id: introAnalysisPanel
                        objectName: "introAnalysisPanel"
                        x: 24
                        width: parent.width - 48
                        client: root.client
                        auth: root.auth
                        libraryId: root.library && root.library.hasIntros ? root.library.publicId : ""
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
