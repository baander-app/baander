pragma Singleton
import QtQuick

/** Puts text on the clipboard, and keeps none of it. */
QtObject {
    id: root

    // The clipboard is reached through a text item.
    readonly property TextEdit item: TextEdit { textFormat: TextEdit.PlainText }

    /** Without a word, for a button that says itself that it has copied. */
    function put(text) {
        root.item.text = text;
        root.item.selectAll();
        root.item.copy();
        root.item.clear();
    }

    function copy(text) {
        root.put(text);
        DesktopToasts.success("Copied to the clipboard.");
    }
}
