import QtQuick
import Baander.Desktop.Components

/** The notifications of the sidebar bell and its panel. The list is read whenever the panel opens. */
Item {
    id: root

    property var client: typeof desktopClient !== "undefined" ? desktopClient : null

    /** The client's own entry for a long live-update outage, as `{ since, isRead }`, or null. */
    property var outage: null
    property bool panelOpen: false
    property string actionError: ""
    /** Emits `arrived` for what comes from now on, also while the window is hidden. */
    property bool watchesArrivals: false

    /** One message for the notifications that came together. */
    signal arrived(string title, string text)

    readonly property alias read: listRead
    readonly property alias notifications: listRead.rows
    readonly property alias loading: listRead.loading
    readonly property alias errorMessage: listRead.errorMessage
    readonly property int unreadCount: unreadRead.value ? unreadRead.value.count : 0
    readonly property int badgeCount: root.unreadCount + (root.outage !== null && !root.outage.isRead ? 1 : 0)

    function refresh() {
        root.actionError = ""
        unreadRead.refresh()
        if (root.errorMessage.length > 0) listRead.retry()
        else listRead.refresh()
    }

    function openPanel() {
        root.panelOpen = true
        listRead.active = true
        root.refresh()
    }

    function closePanel() {
        root.panelOpen = false
    }

    function togglePanel() {
        if (root.panelOpen) root.closePanel()
        else root.openPanel()
    }

    function markOutageRead() {
        if (root.outage !== null) root.outage = { since: root.outage.since, isRead: true }
    }

    /** `done` runs once the server has marked it. */
    function markRead(publicId, done) {
        root.change("notifications.markRead", { publicId: publicId }, done)
    }

    function markAllRead() {
        root.change("notifications.markAllRead", {})
    }

    function deleteNotification(publicId) {
        root.change("notifications.delete", { publicId: publicId })
    }

    function change(name, parameters, done) {
        root.actionError = ""
        actions.call(name, parameters, answer => {
            if (!answer.ok) root.actionError = answer.error
            else if (done) done()
        })
    }

    ClientRead {
        id: unreadRead
        client: root.client
        name: "notifications.unreadCount"
    }

    // A closed panel reads nothing.
    ClientRead {
        id: listRead
        client: root.client
        name: "notifications.list"
        active: false
        visible: root.panelOpen
    }

    ClientWatch {
        client: root.client
        name: "notifications.arrived"
        active: root.watchesArrivals
        onStateChanged: root.arrived(state.title, state.text)
    }

    ClientActions { id: actions; client: root.client }
}
