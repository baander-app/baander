import QtQuick

/** The menu of a text field, in place of the one that Qt draws. It is made when it first opens. */
QtObject {
    id: root
    objectName: "textMenu"
    /** A `TextField` or a `TextArea`. */
    required property Item editor

    property DesktopMenu menu: null
    readonly property Component maker: Component {
        DesktopMenu {
            accessibleName: "Edit text"
            onTriggered: id => root.run(id)
            onClosed: root.editor.persistentSelection = false
        }
    }

    function entries() {
        const editor = root.editor
        const writable = !editor.readOnly
        const chosen = editor.selectedText.length > 0
        // A password can be replaced, but not read.
        const readable = editor.echoMode === undefined || editor.echoMode === TextInput.Normal
        return [
            { id: "undo", label: "Undo", shortcut: "Ctrl+Z", enabled: writable && editor.canUndo },
            { id: "redo", label: "Redo", shortcut: "Ctrl+Shift+Z", enabled: writable && editor.canRedo },
            { separator: true },
            { id: "cut", label: "Cut", shortcut: "Ctrl+X", enabled: writable && chosen && readable },
            { id: "copy", label: "Copy", shortcut: "Ctrl+C", enabled: chosen && readable },
            { id: "paste", label: "Paste", shortcut: "Ctrl+V", enabled: writable && editor.canPaste },
            { id: "delete", label: "Delete", enabled: writable && chosen },
            { separator: true },
            { id: "selectAll", label: "Select all", shortcut: "Ctrl+A", enabled: editor.length > 0 }
        ]
    }

    function run(id) {
        const editor = root.editor
        if (id === "delete") editor.remove(editor.selectionStart, editor.selectionEnd)
        else editor[id]()
    }

    /** The Menu key and Shift+F10 open it below the cursor. */
    function openByKey(event) {
        if (!DesktopKeys.opensMenu(event)) return
        const cursor = root.editor.cursorRectangle
        root.openAt(Qt.point(cursor.x, cursor.y + cursor.height))
        event.accepted = true
    }

    /** Opens it at a point of the field, which keeps its selection meanwhile. */
    function openAt(point) {
        if (root.menu === null) root.menu = root.maker.createObject(root.editor)
        root.editor.forceActiveFocus(Qt.PopupFocusReason)
        root.editor.persistentSelection = true
        root.menu.model = root.entries()
        root.menu.showAt(point.x, point.y)
    }
}
