import QtQuick

/**
 * The log messages that are shown, newest first. A change inserts only the rows that are new, so the view keeps its
 * place and its delegates. A row holds the `recordId`; `record(id)` returns the message.
 */
ListModel {
    id: root
    /** The messages in the order of the rows. */
    property var records: []
    property var byId: new Map()

    function record(id) { return root.byId.get(id) || null }
    function indexOf(id) { return root.records.findIndex(record => record.id === id) }

    /** Follows a change of the list that the core holds: its insertions in their order, then its new length. */
    function apply(change) {
        const records = change.reset ? [] : root.records.slice()
        if (change.reset) {
            root.clear()
            root.byId = new Map()
        }
        for (const insertion of change.inserted) {
            records.splice(insertion.at, 0, ...insertion.records)
            insertion.records.forEach(record => root.byId.set(record.id, record))
            root.insert(insertion.at, insertion.records.map(record => ({ recordId: record.id })))
        }
        for (const record of records.splice(change.count)) root.byId.delete(record.id)
        if (root.count > change.count) root.remove(change.count, root.count - change.count)
        if (change.reset || change.inserted.length > 0 || records.length !== root.records.length) root.records = records
    }
}
