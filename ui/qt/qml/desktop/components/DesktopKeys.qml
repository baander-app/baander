pragma Singleton
import QtQuick

/** Which control has the keyboard focus, and which keys act on it. */
QtObject {
    id: root

    /** Whether the last input was a key. Made with this singleton, `InputMode` has seen the first click as well. */
    readonly property bool keyboard: InputMode.keyboard

    /**
     * Whether `control` shows that the next key goes to it. It does not after a click, and not while the focus is on
     * another Tab stop in it, such as a button of a card.
     */
    function showsFocus(control) {
        if (!control || !control.activeFocus || !root.keyboard) return false;
        let item = control.Window.activeFocusItem;
        while (item && item !== control && !item.activeFocusOnTab) item = item.parent;
        return item === control;
    }

    /** Whether `item` is `scope` or lies in it. */
    function holds(scope, item) {
        while (item && item !== scope) item = item.parent;
        return !!item;
    }

    /** Return, Enter or Space presses it. */
    function activates(event) {
        return event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space;
    }

    /** The Menu key or Shift+F10 opens the menu that a right-click opens. */
    function opensMenu(event) {
        return event.key === Qt.Key_Menu || event.key === Qt.Key_F10 && event.modifiers === Qt.ShiftModifier;
    }

    /** Shift, Ctrl, Alt or Meta is held, as in the shell's shortcuts with arrow keys. */
    function modified(event) {
        return (event.modifiers & ~Qt.KeypadModifier) !== 0;
    }

    /** The row that Up, Down, Home or End goes to from the row `current`, or -1 for another key or an empty list. */
    function rowFor(event, current, count) {
        if (modified(event)) return -1;
        switch (event.key) {
        case Qt.Key_Up: return Math.min(count - 1, Math.max(0, current - 1));
        case Qt.Key_Down: return Math.min(count - 1, current + 1);
        case Qt.Key_Home: return Math.min(count - 1, 0);
        case Qt.Key_End: return count - 1;
        default: return -1;
        }
    }
}
