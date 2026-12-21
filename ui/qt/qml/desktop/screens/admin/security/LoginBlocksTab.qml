import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Login blocks tab: paginated blocked honeypot attempts, delete one or clear all (super admin). */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var blocks: []
    property bool loading: false
    property string errorText: ""
    property string noticeText: ""
    property string actionError: ""
    property int total: 0
    property int limit: 25
    property int offset: 0

    property var deleteTarget: null
    property bool deleteBusy: false
    property string deleteError: ""
    property bool clearBusy: false
    property string clearError: ""

    readonly property bool isSuperAdmin: {
        if (!root.auth) return false;
        if (root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    property alias blockRepeater: blockRepeater
    property alias clearAllButton: clearAllButton
    property alias previousButton: previousButton
    property alias nextButton: nextButton
    property alias deleteDialog: deleteDialog
    property alias clearDialog: clearDialog

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function relativeTime(dateStr) {
        const then = new Date(dateStr);
        if (isNaN(then.getTime())) return String(dateStr || "");
        const minutes = Math.floor((Date.now() - then.getTime()) / 60000);
        if (minutes < 1) return "just now";
        if (minutes < 60) return minutes + "m ago";
        const hours = Math.floor(minutes / 60);
        if (hours < 24) return hours + "h ago";
        const days = Math.floor(hours / 24);
        return days + "d ago";
    }

    function truncate(text, max) {
        const value = String(text || "");
        return value.length > max ? value.slice(0, max) + "…" : value;
    }

    function reload() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.getWithQuery("/api/admin/login-blocks", { limit: root.limit, offset: root.offset }, function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.blocks = [];
                root.total = 0;
                root.errorText = root.apiError(response, "Unable to load login blocks.");
                return;
            }
            const body = response.data ? response.data : {};
            root.blocks = Array.isArray(body.data) ? body.data : [];
            const meta = body.meta ? body.meta : {};
            root.total = Number(meta.total || 0);
            root.limit = Number(meta.limit || root.limit || 25);
            root.offset = Number(meta.offset || root.offset || 0);
        });
    }

    function nextPage() {
        if ((root.offset + root.limit) >= root.total) return;
        root.offset += root.limit;
        root.reload();
    }

    function previousPage() {
        if (root.offset <= 0) return;
        root.offset = Math.max(0, root.offset - root.limit);
        root.reload();
    }

    function reopen(dialog) {
        Qt.callLater(function() { if (!dialog.opened) dialog.open(); });
    }

    function openDelete(block) {
        if (!block) return;
        root.deleteTarget = block;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function submitDelete() {
        if (root.deleteBusy || !root.deleteTarget) return;
        if (!root.api) {
            root.deleteError = "Administrator API is not available.";
            root.reopen(deleteDialog);
            return;
        }
        root.deleteBusy = true;
        root.deleteError = "";
        root.api.remove("/api/admin/login-blocks/" + encodeURIComponent(String(root.deleteTarget.publicId)), {}, function(response) {
            root.deleteBusy = false;
            if (!response || !response.ok) {
                root.deleteError = root.apiError(response, "Could not delete the login block.");
                root.reopen(deleteDialog);
                return;
            }
            deleteDialog.close();
            root.noticeText = "Login block deleted.";
            root.actionError = "";
            root.reload();
        });
    }

    function openClear() {
        root.clearBusy = false;
        root.clearError = "";
        clearDialog.open();
    }

    function submitClear() {
        if (root.clearBusy || !root.isSuperAdmin) return;
        if (!root.api) {
            root.clearError = "Administrator API is not available.";
            root.reopen(clearDialog);
            return;
        }
        root.clearBusy = true;
        root.clearError = "";
        root.api.remove("/api/admin/login-blocks", {}, function(response) {
            root.clearBusy = false;
            if (!response || !response.ok) {
                root.clearError = root.apiError(response, "Could not clear login blocks.");
                root.reopen(clearDialog);
                return;
            }
            clearDialog.close();
            root.offset = 0;
            root.noticeText = "All login blocks deleted.";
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
            spacing: 8

            Row {
                width: parent.width
                spacing: 8

                Column {
                    width: parent.width - clearAllButton.width - 8
                    spacing: 2
                    DesktopText {
                        text: "Login Blocks"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }
                    DesktopText {
                        text: "Bots caught by the login honeypot. " + root.total + " blocked."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                DesktopButton {
                    id: clearAllButton
                    objectName: "loginBlocksClearAllButton"
                    visible: root.isSuperAdmin && root.total > 0
                    text: "Clear All"
                    iconName: "trash"
                    size: "sm"
                    variant: "outline"
                    onClicked: root.openClear()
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
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.topMargin: headerColumn.height + 10
            anchors.bottom: paginationRow.top
            anchors.bottomMargin: 8

            DesktopSkeleton {
                visible: root.loading
                width: parent.width
                height: 80
            }

            DesktopErrorState {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length > 0
                title: "Unable to load login blocks"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.blocks.length === 0
                title: "No blocked attempts recorded."
                description: ""
                iconName: "shield"
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.blocks.length > 0

                Column {
                    width: parent.width
                    spacing: 4
                    topPadding: 4
                    bottomPadding: 12

                    Repeater {
                        id: blockRepeater
                        model: root.blocks
                        delegate: Rectangle {
                            readonly property var block: modelData
                            width: parent.width
                            implicitHeight: blockColumn.implicitHeight + 16
                            height: implicitHeight
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: blockColumn
                                x: 10
                                y: 8
                                width: parent.width - 20
                                spacing: 4

                                RowLayout {
                                    width: parent.width
                                    spacing: 8

                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.preferredWidth: parent.width * 0.28
                                        Layout.minimumWidth: 70
                                        Layout.alignment: Qt.AlignVCenter
                                        text: String(block.ipAddress || "")
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.preferredWidth: parent.width * 0.72
                                        Layout.minimumWidth: 80
                                        Layout.alignment: Qt.AlignVCenter
                                        text: block.email && String(block.email).length > 0 ? String(block.email) : "—"
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        Layout.preferredWidth: 80
                                        Layout.alignment: Qt.AlignVCenter
                                        text: root.relativeTime(block.createdAt)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    DesktopButton {
                                        objectName: "loginBlockDeleteButton-" + String(block.publicId)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "Delete"
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.openDelete(block)
                                    }
                                }

                                RowLayout {
                                    width: parent.width
                                    spacing: 8

                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.preferredWidth: parent.width * 0.45
                                        Layout.minimumWidth: 80
                                        Layout.alignment: Qt.AlignVCenter
                                        text: root.truncate(block.fieldValue, 30)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.warning
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.preferredWidth: parent.width * 0.55
                                        Layout.minimumWidth: 80
                                        Layout.alignment: Qt.AlignVCenter
                                        text: root.truncate(block.userAgent, 40)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        RowLayout {
            id: paginationRow
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.bottom: parent.bottom
            height: 34
            spacing: 8
            visible: root.total > root.limit

            DesktopText {
                Layout.alignment: Qt.AlignVCenter
                text: root.total > 0 ? (root.offset + 1) + "–"
                    + Math.min(root.offset + root.blocks.length, root.total) + " of " + root.total : ""
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            Item { Layout.fillWidth: true; height: 1 }

            DesktopButton {
                id: previousButton
                objectName: "loginBlocksPreviousButton"
                Layout.alignment: Qt.AlignVCenter
                text: "Previous"
                size: "sm"
                variant: "outline"
                enabled: root.offset > 0 && !root.loading
                onClicked: root.previousPage()
            }

            DesktopButton {
                id: nextButton
                objectName: "loginBlocksNextButton"
                Layout.alignment: Qt.AlignVCenter
                text: "Next"
                size: "sm"
                variant: "outline"
                enabled: (root.offset + root.limit) < root.total && !root.loading
                onClicked: root.nextPage()
            }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "deleteLoginBlockDialog"
        title: "Delete login block"
        message: "Delete the login block for " + String(root.deleteTarget ? root.deleteTarget.ipAddress : "") + "?"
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

    DesktopDialog {
        id: clearDialog
        objectName: "clearLoginBlocksDialog"
        title: "Clear All Blocks"
        message: "Permanently delete all " + root.total + " blocked login attempts? This cannot be undone."
        confirmText: root.clearBusy ? "Deleting..." : "Delete All"
        danger: true

        Binding {
            target: clearDialog.confirmButton
            property: "enabled"
            value: !root.clearBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.clearError.length > 0
                text: root.clearError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitClear()
    }
}
