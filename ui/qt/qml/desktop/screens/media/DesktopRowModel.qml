import QtQuick

/**
 * Model of a `Repeater` over a server list. A new list keeps the delegate of every item it still
 * holds, with its focus, open menu and artwork, and changes only the delegates whose item changed.
 * A delegate takes its item from the `json` role: `JSON.parse(model.json)`.
 */
ListModel {
    id: root
    property var items: []
    /** The field that names an item; items that share a name are told apart by their order. */
    property string keyField: "publicId"

    onItemsChanged: root.sync()

    function sync() {
        const seen = {};
        const rows = root.items.map(function(item) {
            const name = String(item[root.keyField]);
            seen[name] = (seen[name] || 0) + 1;
            return { key: name + "#" + seen[name], json: JSON.stringify(item) };
        });
        const kept = new Set(rows.map(row => row.key));
        for (let i = root.count - 1; i >= 0; --i) {
            if (!kept.has(root.get(i).key)) root.remove(i);
        }
        rows.forEach(function(row, index) {
            let from = index;
            while (from < root.count && root.get(from).key !== row.key) ++from;
            if (from === root.count) {
                root.insert(index, row);
                return;
            }
            if (from !== index) root.move(from, index, 1);
            root.setProperty(index, "json", row.json);
        });
    }
}
