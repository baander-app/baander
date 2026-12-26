import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../ops"

/** Login blocks tab: paginated blocked honeypot attempts, delete one or clear all (super admin). */
FocusScope {
    id: root
    property var client: null
    property var auth: null

    readonly property var blocks: blocksRead.rows
    readonly property bool loading: blocksRead.loading
    readonly property string errorText: blocksRead.errorMessage
    property string noticeText: ""
    readonly property int total: blocksRead.total
    readonly property int limit: 25
    readonly property int offset: (blocksRead.page - 1) * root.limit

    property var deleteTarget: null
    property bool deleteBusy: false
    property string deleteError: ""
    property bool clearBusy: false
    property string clearError: ""

    readonly property bool isSuperAdmin: root.auth !== null && root.auth.isSuperAdmin === true

    property alias blockRepeater: blockRepeater
    property alias clearAllButton: clearAllButton
    property alias previousButton: previousButton
    property alias nextButton: nextButton
    property alias deleteDialog: deleteDialog
    property alias clearDialog: clearDialog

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

    ClientRead {
        id: blocksRead
        client: root.client
        name: "admin.loginBlocks"
        parameters: ({ limit: root.limit })
        held: root.deleteBusy || root.clearBusy
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: blockRows; items: root.blocks }

    function reload() { blocksRead.retry(); }

    function nextPage() {
        if (blocksRead.page < blocksRead.pages) blocksRead.page += 1;
    }

    function previousPage() {
        if (blocksRead.page > 1) blocksRead.page -= 1;
    }

    function openDelete(block) {
        if (!block) return;
        root.deleteTarget = block;
        root.deleteBusy = false;
        root.deleteError = "";
        deleteDialog.open();
    }

    function submitDelete() {
        if (!root.deleteTarget) return;
        actions.run(deleteDialog, "delete", "loginBlocks.delete", { publicId: root.deleteTarget.publicId }, function() {
            root.noticeText = "Login block deleted.";
            blocksRead.refresh();
        });
    }

    function openClear() {
        root.clearBusy = false;
        root.clearError = "";
        clearDialog.open();
    }

    function submitClear() {
        if (!root.isSuperAdmin) return;
        actions.run(clearDialog, "clear", "loginBlocks.deleteAll", {}, function() {
            root.noticeText = "All login blocks deleted.";
            blocksRead.refresh();
        });
    }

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
                        heading: true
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
                    onVisibleChanged: if (!visible) DesktopKeys.leave(clearAllButton)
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

                    ArrowGroup {}

                    Repeater {
                        id: blockRepeater
                        model: blockRows
                        delegate: Rectangle {
                            readonly property var block: JSON.parse(model.json)
                            Accessible.role: Accessible.ListItem
                            Accessible.name: [["IP address", block.ipAddress], ["Email", block.email], ["Blocked", root.relativeTime(block.createdAt)],
                                ["Field value", root.truncate(block.fieldValue, 30)], ["User agent", root.truncate(block.userAgent, 40)]]
                                .filter(cell => cell[1]).map(cell => cell.join(": ")).join(", ")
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
                                        Accessible.ignored: true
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
                                        Accessible.ignored: true
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        Layout.preferredWidth: DesktopTheme.scaled(80)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: root.relativeTime(block.createdAt)
                                        Accessible.ignored: true
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    DesktopButton {
                                        objectName: "loginBlockDeleteButton-" + String(block.publicId)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "Delete"
                                        Accessible.name: text + ": " + String(block.ipAddress || "")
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
                                        Accessible.ignored: true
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
                                        Accessible.ignored: true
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
            height: DesktopTheme.scaled(34)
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
        holdsInput: false

        Binding {
            target: deleteDialog.confirmButton
            property: "enabled"
            value: !root.deleteBusy
        }

        contentComponent: Component {
            DesktopErrorText {
                width: parent ? parent.width : 420
                text: root.deleteError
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
        holdsInput: false

        Binding {
            target: clearDialog.confirmButton
            property: "enabled"
            value: !root.clearBusy
        }

        contentComponent: Component {
            DesktopErrorText {
                width: parent ? parent.width : 420
                text: root.clearError
            }
        }

        onAccepted: root.submitClear()
    }
}
