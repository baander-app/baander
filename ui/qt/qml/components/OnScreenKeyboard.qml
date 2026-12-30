import QtQuick
import Baander.Theme

/**
 * The keys that a remote types with: rows of signs, and Space and Delete in the room that the last row leaves. The page
 * shows what is typed, as with a TypedText. A real keyboard and the digits of a remote type too, also from elsewhere on
 * the page when it hands its keys to type().
 */
FocusScope {
    id: root
    property string text: ""
    /** `search`, `address` or `digits`. */
    property string layout: "search"
    property int columns: 6
    property int maxLength: 200
    property int keyHeight: 76
    property int keyGap: 12
    property int activeKeyIndex: 0

    readonly property bool hasSpace: root.layout === "search"
    readonly property string signs: {
        if (root.layout === "digits") return "1234567890";
        if (root.layout === "address") return "abcdefghijklmnopqrstuvwxyz1234567890.:/-_[]";
        return "abcdefghijklmnopqrstuvwxyzæøå1234567890";
    }
    /** The signs, and `space` and `delete`. */
    readonly property var keys: root.signs.split("").concat(root.hasSpace ? ["space", "delete"] : ["delete"])
    readonly property int keyCount: root.keys.length
    readonly property real cell: (root.width - (root.columns - 1) * root.keyGap) / root.columns
    readonly property int rowCount: Math.floor(root.signs.length / root.columns) + 1

    readonly property alias keyRepeater: keyRepeater

    /** A real keyboard has typed something. */
    signal typed()

    implicitWidth: root.columns * root.keyHeight + (root.columns - 1) * root.keyGap
    implicitHeight: root.rowCount * root.keyHeight + (root.rowCount - 1) * root.keyGap
    width: implicitWidth
    height: implicitHeight

    function labelOf(key: string): string {
        if (key === "space") return "Space";
        return key === "delete" ? "Delete" : key;
    }

    /** The left side and the width of a key. */
    function spanOf(index: int): var {
        const step = root.cell + root.keyGap;
        const beforeWords = root.signs.length % root.columns;
        if (index < root.signs.length) return { x: (index % root.columns) * step, width: root.cell };
        const words = root.keyCount - root.signs.length;
        const width = (root.width - beforeWords * step - (words - 1) * root.keyGap) / words;
        return { x: beforeWords * step + (index - root.signs.length) * (width + root.keyGap), width: width };
    }

    function add(signs: string) {
        if (root.text.length + signs.length <= root.maxLength) root.text += signs;
    }

    function deleteLast() {
        // A sign beyond the first 65,536 takes two places.
        root.text = root.text.replace(/(?:[\ud800-\udbff][\udc00-\udfff]|[^])$/, "");
    }

    function activateKey(index: int) {
        const key = root.keys[index];
        if (key === "delete") root.deleteLast();
        else if (key !== undefined) root.add(key === "space" ? " " : key);
    }

    function clear() {
        root.text = "";
    }

    function canType(signs: string): bool {
        if (signs.length === 0 || Array.from(signs).some(sign => sign < " " || sign >= "\u007f" && sign < "\u00a0")) return false;
        if (root.layout === "digits") return /^[0-9]+$/.test(signs);
        return root.hasSpace || !signs.includes(" ");
    }

    /** Takes what a real keyboard types. False for a key that types nothing here. */
    function type(event: var): bool {
        const [control, alt, meta] = [Qt.ControlModifier, Qt.AltModifier, Qt.MetaModifier].map(modifier => (event.modifiers & modifier) !== 0);
        // On Windows both together are AltGr, which types signs.
        if (meta || control !== alt) return false;
        // The digits of a remote come without a text.
        const signs = event.text.length === 0 && event.key >= Qt.Key_0 && event.key <= Qt.Key_9 ? String(event.key - Qt.Key_0) : event.text;
        if (event.key === Qt.Key_Backspace) root.deleteLast();
        else if (!root.canType(signs)) return false;
        // A space alone would look like an empty field.
        else if (root.text.length > 0 || signs.trim().length > 0) root.add(signs);
        root.typed();
        return true;
    }

    function focusKey(index: int) {
        root.activeKeyIndex = Math.max(0, Math.min(root.keyCount - 1, index));
        const key = keyRepeater.itemAt(root.activeKeyIndex);
        if (key) key.forceActiveFocus();
    }

    function focusInitial() {
        root.focusKey(root.activeKeyIndex);
    }

    function keyItems(): var {
        return root.keys.map((key, index) => keyRepeater.itemAt(index));
    }

    Repeater {
        id: keyRepeater
        model: root.keys

        delegate: Focusable {
            id: keyItem
            required property int index
            required property string modelData
            readonly property var span: root.spanOf(keyItem.index)

            objectName: "key-" + keyItem.modelData
            repeats: true
            grows: false
            spaceActivates: !root.hasSpace
            x: keyItem.span.x
            y: Math.min(root.rowCount - 1, Math.floor(keyItem.index / root.columns)) * (root.keyHeight + root.keyGap)
            width: keyItem.span.width
            height: root.keyHeight
            radius: Theme.radius.sm

            Accessible.role: Accessible.Button
            Accessible.name: root.labelOf(keyItem.modelData)
            Accessible.onPressAction: root.activateKey(keyItem.index)

            onActivated: root.activateKey(keyItem.index)
            onActiveFocusChanged: if (activeFocus) root.activeKeyIndex = keyItem.index

            Rectangle {
                anchors.fill: parent
                radius: keyItem.radius
                color: Theme.color.secondary
            }

            TypeText {
                anchors.fill: parent
                text: root.labelOf(keyItem.modelData)
                typeRole: Theme.text.body
                color: Theme.color.secondaryForeground
                horizontalAlignment: Text.AlignHCenter
                Accessible.ignored: true
            }
        }
    }

    // An arrow that leads out of the keys is the page's.
    Keys.onPressed: function(event) {
        const next = Arrows.next(keyRepeater.itemAt(root.activeKeyIndex), root.keyItems(), event.key, true);
        if (next) next.forceActiveFocus();
        event.accepted = next !== null || root.type(event);
    }
}
