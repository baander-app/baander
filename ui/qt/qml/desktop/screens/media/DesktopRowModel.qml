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

    /** What names each of `items` among the rows. */
    function keysOf(items) {
        const seen = {};
        return items.map(function(item) {
            const name = String(item[root.keyField]);
            seen[name] = (seen[name] || 0) + 1;
            return name + "#" + seen[name];
        });
    }

    function sync() {
        const keys = root.keysOf(root.items);
        root.show(root.items.map((item, index) => ({ key: keys[index], json: JSON.stringify(item) })));
    }

    /** Shows `rows`, each with a `key` from `keysOf` and its item as `json`, for a view that picks them from a longer list. */
    function show(rows) {
        const wanted = new Set(rows.map(row => row.key));
        const held = new Set();
        for (let i = root.count - 1; i >= 0; --i) {
            const key = root.get(i).key;
            if (wanted.has(key)) held.add(key);
            else root.remove(i);
        }
        rows.forEach(function(row, index) {
            if (!held.has(row.key)) {
                root.insert(index, row);
                return;
            }
            let from = index;
            while (root.get(from).key !== row.key) ++from;
            if (from !== index) root.move(from, index, 1);
            root.setProperty(index, "json", row.json);
        });
    }
}
