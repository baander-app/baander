pragma Singleton
import QtQuick
import Baander.DesktopTheme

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

    /**
     * Closes `form`, which a button has opened on a page, with `close`. The focus in it goes back to that button, which
     * `opener` returns, because closing can make it anew.
     */
    function closeForm(form, opener, close) {
        const held = root.holds(form, form.Window.activeFocusItem);
        const before = held ? form.nextItemInFocusChain(false) : null;
        close();
        if (held) root.focusOr(opener(), before);
    }

    /** Takes the focus out of `item`, which closes or hides: to `target`, such as the row that opened it, or to the stop before it. */
    function leave(item, target) {
        if (item.parent.visible && root.holds(item, item.Window.activeFocusItem)) root.focusOr(target, item.nextItemInFocusChain(false));
    }

    readonly property FocusReveal reveal: FocusReveal {}

    function focusOr(target, before) {
        root.reveal.focusByTab(target && target.visible ? target : before, Qt.BacktabFocusReason);
    }

    /** Return, Enter or Space presses it. */
    function activates(event) {
        return event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space;
    }

    /**
     * Whether the key presses the control that asks, which takes the key then. The repeats of a held key count only where
     * it went down: a Return that opens a dialog must not go on to press what gets the focus there.
     */
    function presses(event) {
        if (!activates(event)) return false;
        event.accepted = true;
        return !event.isAutoRepeat || InputMode.pressBeganHere();
    }

    /** The Menu key or Shift+F10 opens the menu that a right-click opens. */
    function opensMenu(event) {
        return event.key === Qt.Key_Menu || event.key === Qt.Key_F10 && event.modifiers === Qt.ShiftModifier;
    }

    /** Shift, Ctrl, Alt or Meta is held, as in the shell's shortcuts with arrow keys. */
    function modified(event) {
        return (event.modifiers & ~Qt.KeypadModifier) !== 0;
    }

    /**
     * Up, Down, Page Up, Page Down, Home and End scroll the list or area that holds the focus. When none does, the
     * largest one in `scope` moves. False for another key and when nothing overflows. Up and Down stay with a text field.
     */
    function scrolls(event, scope) {
        const pages = event.key === Qt.Key_PageDown ? 1 : event.key === Qt.Key_PageUp ? -1 : 0;
        const lines = event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Up ? -1 : 0;
        const edge = event.key === Qt.Key_Home || event.key === Qt.Key_End;
        if (pages === 0 && lines === 0 && !edge || modified(event)) return false;
        const focused = scope.Window.activeFocusItem;
        if (lines !== 0 && (focused instanceof TextInput || focused instanceof TextEdit)) return false;
        const view = scrollableAround(focused, scope) || largestScrollableIn(scope);
        if (!view) return false;
        const first = view.originY;
        const last = first + view.contentHeight - view.height;
        // A line of the page before stays in sight.
        const target = edge ? (event.key === Qt.Key_Home ? first : last)
            : view.contentY + pages * view.height * 0.9 + lines * DesktopTheme.scaled(48);
        view.contentY = Math.max(first, Math.min(last, target));
        return true;
    }

    function overflows(item) {
        return item instanceof Flickable && item.visible && item.contentHeight > item.height + 1;
    }

    function scrollableAround(item, scope) {
        while (item && item !== scope) {
            if (overflows(item)) return item;
            item = item.parent;
        }
        return null;
    }

    function largestScrollableIn(item) {
        if (!item.visible) return null;
        if (overflows(item)) return item;
        let largest = null;
        for (const child of item.children) {
            const found = largestScrollableIn(child);
            if (found && (!largest || found.width * found.height > largest.width * largest.height)) largest = found;
        }
        return largest;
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
