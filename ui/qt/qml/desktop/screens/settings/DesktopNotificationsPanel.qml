import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The notifications panel, which opens above the bell of the sidebar. `openRequested` names the page to open, and
 * `choicesRequested` asks for the kinds of notifications in the settings.
 */
FocusScope {
    id: root

    property var center: null
    property real panelX: 8
    /** Where the lower edge of the panel lies. */
    property real panelBottom: root.height - 8
    property real panelWidth: 340
    property real panelMaxHeight: 440
    /** Whether the account may open the pages of the administration. */
    property bool isAdmin: false

    readonly property bool open: root.center ? root.center.panelOpen : false
    /** Has the focus again after the panel closes. */
    property Item opener: null

    readonly property alias panel: panel
    readonly property alias closeButton: closeButton
    readonly property alias markAllButton: markAllButton
    readonly property alias choicesButton: choicesButton
    readonly property alias retryButton: retryButton
    readonly property alias emptyLabel: emptyLabel
    readonly property alias errorLabel: errorLabel
    readonly property alias loadingLabel: loadingLabel
    readonly property alias actionErrorLabel: actionErrorLabel
    readonly property alias notificationsRepeater: notificationsRepeater
    readonly property alias loadMoreButton: loadMoreButton
    readonly property alias outageRow: outageRow

    signal closeRequested()
    signal openRequested(string path)
    signal choicesRequested()

    anchors.fill: parent
    visible: root.open
    enabled: root.open
    z: 1800

    Accessible.role: Accessible.Dialog
    Accessible.name: "Notifications"
    Accessible.focusable: true

    TabFence {
        scope: root
        active: root.open
    }

    onOpenChanged: {
        if (root.open) {
            root.opener = root.Window.activeFocusItem
            // An item takes no focus until `enabled` has followed `open`.
            Qt.callLater(() => { if (root.open) root.forceActiveFocus() })
        } else if (root.opener) root.opener.forceActiveFocus()
    }

    Keys.onEscapePressed: root.closePanel()

    function closePanel() {
        root.closeRequested()
        if (root.center) root.center.closePanel()
    }

    function markAllRead() {
        if (!root.center) return
        root.center.markOutageRead()
        if (root.center.unreadCount > 0) root.center.markAllRead()
    }

    /** The page a notification is about, or an empty string. */
    function subjectPath(notification) {
        switch (notification.openKind) {
        case "party": return "/party/" + encodeURIComponent(notification.openId)
        case "podcastEpisode": return PodcastRoutes.episode(notification.openId)
        case "podcastShow": return PodcastRoutes.show(notification.openId)
        }
        const source = String(notification.eventType).split(".")[0]
        if (source === "party") return "/party/invitations"
        if (!root.isAdmin) return ""
        switch (source) {
        case "security": return "/admin/security?tab=users"
        case "background_jobs": return "/admin?tab=jobs"
        case "library": return "/admin/library"
        case "user":
        case "admin_operations": return "/admin"
        default: return ""
        }
    }

    function openSubject(notification) {
        const open = () => {
            root.closePanel()
            root.openRequested(root.subjectPath(notification))
        }
        if (notification.isRead) open()
        else root.center.markRead(notification.publicId, open)
    }

    SettingsDates { id: dates }

    Rectangle {
        anchors.fill: parent
        color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                       DesktopTheme.color.background.b, 0.4)
        MouseArea {
            anchors.fill: parent
            onClicked: root.closePanel()
        }
    }

    Rectangle {
        id: panel
        objectName: "desktopNotificationsPanel"
        x: root.panelX
        y: root.panelBottom - height
        width: Math.min(root.panelWidth, root.width - 2 * root.panelX)
        height: Math.min(panelContent.implicitHeight + 24, root.panelMaxHeight, root.panelBottom - 8)
        radius: DesktopTheme.radius.xl
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1

        MouseArea {
            anchors.fill: parent
        }

        ColumnLayout {
            id: panelContent
            anchors.fill: parent
            anchors.margins: 12
            spacing: 8

            RowLayout {
                id: headerRow
                Layout.fillWidth: true
                spacing: 8

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: "Notifications"
                    heading: true
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }

                DesktopBadge {
                    Layout.alignment: Qt.AlignVCenter
                    visible: root.center ? root.center.badgeCount > 0 : false
                    text: root.center ? String(root.center.badgeCount) : "0"
                    variant: "danger"
                }

                DesktopIconButton {
                    id: closeButton
                    objectName: "desktopNotificationsClose"
                    Layout.alignment: Qt.AlignVCenter
                    iconName: "close"
                    tooltip: "Close notifications"
                    size: "iconSm"
                    variant: "ghost"
                    onClicked: root.closePanel()
                }
            }

            Flow {
                Layout.fillWidth: true
                spacing: 4

                DesktopButton {
                    id: choicesButton
                    objectName: "desktopNotificationsChoices"
                    text: "Choose notifications"
                    variant: "ghost"
                    size: "sm"
                    onClicked: {
                        root.closePanel()
                        root.choicesRequested()
                    }
                }

                DesktopButton {
                    id: markAllButton
                    objectName: "desktopNotificationsMarkAll"
                    visible: root.center ? root.center.badgeCount > 0 : false
                    onVisibleChanged: if (!visible && root.open && markAllButton.activeFocus) closeButton.forceActiveFocus()
                    text: "Mark all read"
                    variant: "ghost"
                    size: "sm"
                    onClicked: root.markAllRead()
                }
            }

            Rectangle {
                Layout.fillWidth: true
                Layout.preferredHeight: 1
                color: DesktopTheme.color.border
            }

            DesktopErrorText {
                id: actionErrorLabel
                objectName: "desktopNotificationsActionError"
                Layout.fillWidth: true
                visible: root.center ? root.center.actionError.length > 0 : false
                text: root.center ? root.center.actionError : ""
                typeRole: DesktopTheme.text.caption
            }

            DesktopScrollArea {
                Layout.fillWidth: true
                Layout.fillHeight: true
                Layout.minimumHeight: 0
                Layout.preferredHeight: listColumn.implicitHeight

                Column {
                    id: listColumn
                    width: parent.width
                    spacing: 6

                    DesktopListRow {
                        id: outageRow
                        objectName: "desktopNotificationsOutage"
                        readonly property var entry: root.center ? root.center.outage : null
                        width: parent.width
                        visible: outageRow.entry !== null
                        title: "Live updates unavailable"
                        subtitle: outageRow.entry
                            ? "Since " + new Date(outageRow.entry.since).toLocaleTimeString(Qt.locale(), Locale.ShortFormat)
                            : ""
                        selected: outageRow.entry !== null && !outageRow.entry.isRead
                        onActivated: if (root.center) root.center.markOutageRead()
                    }

                    DesktopText {
                        id: loadingLabel
                        objectName: "desktopNotificationsLoading"
                        width: parent.width
                        visible: root.center ? (root.center.loading && root.center.notifications.length === 0) : false
                        text: "Loading notifications…"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                    }

                    RowLayout {
                        width: parent.width
                        visible: root.center ? (root.center.errorMessage.length > 0) : false
                        spacing: 8

                        DesktopErrorText {
                            id: errorLabel
                            objectName: "desktopNotificationsError"
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            Layout.alignment: Qt.AlignTop
                            text: root.center ? root.center.errorMessage : ""
                            typeRole: DesktopTheme.text.caption
                        }

                        DesktopButton {
                            id: retryButton
                            objectName: "desktopNotificationsRetry"
                            Layout.alignment: Qt.AlignTop
                            text: "Retry"
                            variant: "ghost"
                            size: "sm"
                            onClicked: if (root.center) root.center.refresh()
                        }
                    }

                    DesktopText {
                        id: emptyLabel
                        objectName: "desktopNotificationsEmpty"
                        width: parent.width
                        visible: root.center ? (!root.center.loading && root.center.errorMessage.length === 0
                            && root.center.notifications.length === 0 && root.center.outage === null) : false
                        text: "No notifications"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                    }

                    Column {
                        width: parent.width
                        spacing: 6

                        ArrowGroup {}

                        Repeater {
                            id: notificationsRepeater
                            model: DesktopRowModel { items: root.center ? root.center.notifications : [] }

                            delegate: Rectangle {
                                readonly property var notification: JSON.parse(model.json)
                                readonly property bool opens: root.subjectPath(notification).length > 0
                                objectName: "desktopNotification-" + String(notification.publicId || index)
                                width: parent.width
                                height: rowColumn.implicitHeight + 16
                                radius: DesktopTheme.radius.md
                                color: notification.isRead ? DesktopTheme.color.secondary : DesktopTheme.color.highlight
                                border.width: 1
                                border.color: opener.containsMouse ? DesktopTheme.color.primary : DesktopTheme.color.border

                                Accessible.role: Accessible.ListItem
                                Accessible.name: [notification.isRead ? "" : "Unread", titleLabel.text, bodyLabel.text, dateLabel.text]
                                    .filter(part => part.length > 0).join(", ")

                                MouseArea {
                                    id: opener
                                    anchors.fill: parent
                                    enabled: opens
                                    hoverEnabled: true
                                    cursorShape: opens ? Qt.PointingHandCursor : Qt.ArrowCursor
                                    onClicked: root.openSubject(notification)
                                }

                                Column {
                                    id: rowColumn
                                    x: 10
                                    y: 8
                                    width: parent.width - 20
                                    spacing: 4

                                    RowLayout {
                                        width: parent.width
                                        spacing: 6

                                        Rectangle {
                                            visible: !notification.isRead
                                            Layout.alignment: Qt.AlignVCenter
                                            Layout.preferredWidth: 6
                                            Layout.preferredHeight: 6
                                            radius: 3
                                            color: DesktopTheme.color.primary
                                        }

                                        DesktopText {
                                            id: titleLabel
                                            Layout.fillWidth: true
                                            Layout.minimumWidth: 0
                                            Layout.alignment: Qt.AlignVCenter
                                            text: notification.title
                                                ? String(notification.title)
                                                : String(notification.eventType || "Notification")
                                            typeRole: DesktopTheme.text.bodySm
                                            fontWeight: notification.isRead ? 400 : 600
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                    }

                                    DesktopText {
                                        id: bodyLabel
                                        width: parent.width
                                        visible: notification.body !== null && notification.body !== undefined
                                            && String(notification.body).length > 0
                                        text: notification.body ? String(notification.body) : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.Wrap
                                        maximumLineCount: 2
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        id: dateLabel
                                        width: parent.width
                                        text: dates.relative(notification.createdAt)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                    }

                                    Row {
                                        spacing: 6

                                        DesktopButton {
                                            objectName: "desktopNotificationOpen-" + String(notification.publicId || index)
                                            visible: opens
                                            text: notification.category === "party" ? "Join" : "Open"
                                            Accessible.name: text + ": " + titleLabel.text
                                            variant: "ghost"
                                            size: "sm"
                                            onClicked: root.openSubject(notification)
                                        }

                                        DesktopButton {
                                            objectName: "desktopNotificationMarkRead-" + String(notification.publicId || index)
                                            visible: !notification.isRead
                                            text: "Mark read"
                                            Accessible.name: text + ": " + titleLabel.text
                                            variant: "ghost"
                                            size: "sm"
                                            onClicked: if (root.center) root.center.markRead(notification.publicId)
                                        }

                                        DesktopButton {
                                            objectName: "desktopNotificationDelete-" + String(notification.publicId || index)
                                            text: "Delete"
                                            Accessible.name: text + ": " + titleLabel.text
                                            variant: "ghost"
                                            size: "sm"
                                            onClicked: if (root.center) root.center.deleteNotification(notification.publicId)
                                        }
                                    }
                                }
                            }
                        }
                    }

                    DesktopErrorText {
                        width: parent.width
                        visible: text.length > 0
                        text: root.center ? root.center.read.moreError : ""
                        typeRole: DesktopTheme.text.caption
                    }

                    DesktopButton {
                        id: loadMoreButton
                        objectName: "desktopNotificationsLoadMore"
                        visible: root.center ? !root.center.read.complete : false
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: root.center && root.center.read.loadingMore ? "Loading…" : "Load more"
                        variant: "ghost"
                        size: "sm"
                        enabled: root.center ? !root.center.read.loadingMore : false
                        onClicked: root.center.read.more()
                    }
                }
            }
        }
    }
}
