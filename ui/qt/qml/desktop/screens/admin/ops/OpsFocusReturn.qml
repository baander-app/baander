import QtQuick
import Baander.Desktop.Components

/** Takes the focus out of a card or a button that closes or hides. */
FocusReveal {
    /** To `target`, such as the row that opened the card, or to the Tab stop before `item`. */
    function leave(item, target) {
        if (!item.parent.visible || !DesktopKeys.holds(item, item.Window.activeFocusItem)) return
        focusByTab(target && target.visible ? target : item.nextItemInFocusChain(false), Qt.BacktabFocusReason)
    }
}
