import QtQuick

/**
 * Desktop notification state for the sidebar bell and notifications panel. The center reads when
 * the panel opens, after every read or delete action, and in `follow()` when the server reports a
 * change.
 */
QtObject {
    id: root

    property var api: null
    property var controller: null

    property var notifications: []
    property int unreadCount: 0
    /** The client's own entry for a long live-update outage, as `{ since, isRead }`, or null. */
    property var outage: null
    readonly property int badgeCount: root.unreadCount + (root.outage !== null && !root.outage.isRead ? 1 : 0)
    property string nextCursor: ""
    property bool loading: false
    property bool loadingMore: false
    property bool refreshing: false
    property string errorMessage: ""
    property string actionError: ""
    property bool panelOpen: false
    property int loadedCount: 0
    property int countSerial: 0
    property int listSerial: 0
    property bool ready: false

    signal changed()

    function hasApi() {
        return root.api !== null && root.api !== undefined && typeof root.api.get === "function"
    }

    function errorText(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error)
        if (response && response.status > 0) return fallback + " (HTTP " + response.status + ")."
        return fallback
    }

    onApiChanged: if (root.ready && root.hasApi()) root.loadUnreadCount()
    Component.onCompleted: {
        root.ready = true
        if (root.hasApi()) root.loadUnreadCount()
    }

    function getList(query, done) {
        if (!root.hasApi()) {
            done({ ok: false, error: "The desktop API bridge is not connected." })
            return
        }
        if (typeof root.api.getWithQuery === "function") root.api.getWithQuery("/api/notifications/", query, done)
        else root.api.get("/api/notifications/", done)
    }

    function loadUnreadCount(done) {
        if (!root.hasApi()) return
        const serial = ++root.countSerial
        root.api.get("/api/notifications/unread-count", function(response) {
            const usable = serial === root.countSerial && !!response && response.ok
            if (usable) {
                const payload = response.data || {}
                let count = 0
                if (payload.data && typeof payload.data.count === "number") count = payload.data.count
                else if (typeof payload.count === "number") count = payload.count
                root.unreadCount = Math.max(0, count)
                root.changed()
            }
            if (done) done(usable)
        })
    }

    /** Reads as many notifications again as are loaded. With `done`, a failed read keeps them silently. */
    function refreshList(done) {
        if (!root.hasApi()) return
        if (!done) {
            root.loading = true
            root.errorMessage = ""
        }
        root.readPages(++root.listSerial, root.notifications.length, [], "", done)
    }

    function readPages(serial, wanted, rows, cursor, done) {
        root.getList(cursor.length > 0 ? { limit: 50, cursor: cursor } : { limit: 50 }, function(response) {
            if (serial !== root.listSerial) {
                if (done) done(false)
                return
            }
            if (!response || !response.ok) {
                if (root.loading) root.errorMessage = root.errorText(response, "Could not load notifications.")
                root.loading = false
                root.changed()
                if (done) done(false)
                return
            }
            const payload = response.data || {}
            const merged = root.mergeNotifications(rows, payload.data)
            const nextCursor = payload.nextCursor ? String(payload.nextCursor) : ""
            if (merged.length < wanted && nextCursor.length > 0) {
                root.readPages(serial, wanted, merged, nextCursor, done)
                return
            }
            root.loading = false
            if (JSON.stringify(merged) !== JSON.stringify(root.notifications)) root.notifications = merged
            root.nextCursor = nextCursor
            root.errorMessage = ""
            root.loadedCount = root.notifications.length
            root.changed()
            if (done) done(true)
        })
    }

    function mergeNotifications(rows, incoming) {
        const merged = rows.slice()
        for (const item of Array.isArray(incoming) ? incoming : []) {
            if (!merged.some(row => row && item && row.publicId === item.publicId)) merged.push(item)
        }
        return merged
    }

    function refresh() {
        if (!root.hasApi()) return
        root.refreshing = true
        root.actionError = ""
        root.loadUnreadCount()
        root.refreshList()
        root.refreshing = false
    }

    /** Reads again what the bell and an open panel show, then calls `done(ok)`. */
    function follow(done) {
        if (!root.hasApi()) {
            done(false)
            return
        }
        root.loadUnreadCount(function(counted) {
            if (counted && root.panelOpen) root.refreshList(done)
            else done(counted)
        })
    }

    function loadMore() {
        if (!root.hasApi() || root.loadingMore || root.nextCursor.length === 0) return
        root.loadingMore = true
        root.loading = false
        const serial = ++root.listSerial
        root.getList({ limit: 50, cursor: root.nextCursor }, function(response) {
            root.loadingMore = false
            if (serial !== root.listSerial) return
            if (!response || !response.ok) {
                root.errorMessage = root.errorText(response, "Could not load more notifications.")
                root.changed()
                return
            }
            const payload = response.data || {}
            root.notifications = root.mergeNotifications(root.notifications, payload.data)
            root.nextCursor = payload.nextCursor ? String(payload.nextCursor) : ""
            root.loadedCount = root.notifications.length
            root.changed()
        })
    }

    function markOutageRead() {
        if (root.outage !== null) root.outage = { since: root.outage.since, isRead: true }
    }

    function openPanel() {
        root.panelOpen = true
        root.refresh()
        root.changed()
    }

    function closePanel() {
        root.panelOpen = false
        root.changed()
    }

    function togglePanel() {
        if (root.panelOpen) root.closePanel()
        else root.openPanel()
    }

    function updateLocalRead(publicId) {
        const next = []
        let wasUnread = false
        for (let i = 0; i < root.notifications.length; ++i) {
            const original = root.notifications[i]
            const item = original && typeof original === "object" ? JSON.parse(JSON.stringify(original)) : original
            if (item && item.publicId === publicId) {
                if (!item.isRead) wasUnread = true
                item.isRead = true
            }
            next.push(item)
        }
        root.notifications = next
        if (wasUnread) root.unreadCount = Math.max(0, root.unreadCount - 1)
        root.changed()
    }

    function markRead(publicId, done) {
        if (!publicId || !root.api || typeof root.api.patch !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.actionError = ""
        root.api.patch("/api/notifications/" + encodeURIComponent(publicId) + "/read", {}, function(response) {
            if (!response || !response.ok) {
                const message = root.errorText(response, "Could not mark notification as read. Try again.")
                root.actionError = message
                root.changed()
                if (done) done(false, message)
                return
            }
            root.updateLocalRead(publicId)
            root.refresh()
            if (done) done(true, "")
        })
    }

    function markAllRead(done) {
        if (!root.api || typeof root.api.patch !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.actionError = ""
        root.api.patch("/api/notifications/read-all", {}, function(response) {
            if (!response || !response.ok) {
                const message = root.errorText(response, "Could not mark notifications as read. Try again.")
                root.actionError = message
                root.changed()
                if (done) done(false, message)
                return
            }
            const next = []
            for (let i = 0; i < root.notifications.length; ++i) {
                const item = JSON.parse(JSON.stringify(root.notifications[i]))
                item.isRead = true
                next.push(item)
            }
            root.notifications = next
            root.unreadCount = 0
            root.changed()
            root.refresh()
            if (done) done(true, "")
        })
    }

    function deleteNotification(publicId, done) {
        if (!publicId) return
        const send = function(doneResponse) {
            if (typeof root.api.remove === "function") root.api.remove("/api/notifications/" + encodeURIComponent(publicId), {}, doneResponse)
            else if (typeof root.api.del === "function") root.api.del("/api/notifications/" + encodeURIComponent(publicId), {}, doneResponse)
            else doneResponse({ ok: false, error: "The desktop API bridge is not connected." })
        }
        if (!root.api) {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.actionError = ""
        send(function(response) {
            if (!response || !response.ok) {
                const message = root.errorText(response, "Could not delete the notification.")
                root.actionError = message
                root.changed()
                if (done) done(false, message)
                return
            }
            const next = []
            for (let i = 0; i < root.notifications.length; ++i) {
                const item = root.notifications[i]
                if (item && item.publicId === publicId) {
                    if (!item.isRead) root.unreadCount = Math.max(0, root.unreadCount - 1)
                    continue
                }
                next.push(item)
            }
            root.notifications = next
            root.changed()
            root.refresh()
            if (done) done(true, "")
        })
    }
}
