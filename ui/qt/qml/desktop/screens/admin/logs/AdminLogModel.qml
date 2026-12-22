import QtQuick

/**
 * The log messages that are shown, newest first and at most `limit`. A merge inserts only the rows that are new, so the
 * view keeps its place and its delegates. A row holds the `recordId`; `record(id)` returns the message.
 */
ListModel {
    id: root
    property int limit: 5000
    /** The messages in the order of the rows. */
    property var records: []
    /** Older messages were dropped, or would be. */
    readonly property bool limited: root.records.length >= root.limit
    property var byId: new Map()

    function order(a, b) {
        const left = a.timestamp || ""
        const right = b.timestamp || ""
        if (left !== right) return left > right ? -1 : 1
        return a.id > b.id ? -1 : (a.id < b.id ? 1 : 0)
    }

    function record(id) { return root.byId.get(id) || null }
    function indexOf(id) { return root.records.findIndex(record => record.id === id) }

    function reset() {
        root.clear()
        root.byId = new Map()
        root.records = []
    }

    /** Adds the messages that are not here yet; they may come in any order. Returns how many were new. */
    function merge(incoming) {
        const fresh = []
        for (const record of incoming) {
            if (root.byId.has(record.id)) continue
            root.byId.set(record.id, record)
            fresh.push(record)
        }
        if (fresh.length === 0) return 0
        fresh.sort(root.order)
        const shown = root.records
        const merged = []
        let at = 0
        for (let next = 0; next < fresh.length;) {
            while (at < shown.length && root.order(shown[at], fresh[next]) < 0) merged.push(shown[at++])
            const row = merged.length
            const run = []
            while (next < fresh.length && (at === shown.length || root.order(fresh[next], shown[at]) < 0)) {
                run.push({ recordId: fresh[next].id })
                merged.push(fresh[next++])
            }
            root.insert(row, run)
        }
        root.keep(merged.concat(shown.slice(at)), root.limit)
        return fresh.length
    }

    /** Drops the messages from before `time`, for a view of the last minutes or hours. */
    function dropBefore(time) {
        let length = root.records.length
        while (length > 0 && Date.parse(root.records[length - 1].timestamp) < time) --length
        if (length < root.records.length) root.keep(root.records, length)
    }

    function keep(records, length) {
        for (const record of records.slice(length)) root.byId.delete(record.id)
        if (root.count > length) root.remove(length, root.count - length)
        root.records = records.slice(0, length)
    }
}
