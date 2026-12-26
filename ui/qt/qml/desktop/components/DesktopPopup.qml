import QtQuick
import QtQuick.Controls.Basic

/**
 * A popup that a screen reader announces by `accessibleName` and `accessibleRole` when it opens. Unless its content has
 * taken the focus by then, `firstControl()` gets it. Page Up, Page Down, Home and End scroll what overflows in it.
 */
Popup {
    id: root
    property string accessibleName: ""
    property int accessibleRole: Accessible.Dialog

    // `Accessible` attaches to items only, and the item that draws a popup has no other name in QML.
    readonly property Item frame: root.contentItem ? root.contentItem.parent : null
    readonly property list<QtObject> naming: [
        Binding { target: root.frame ? root.frame.Accessible : null; property: "name"; value: root.accessibleName },
        Binding { target: root.frame ? root.frame.Accessible : null; property: "role"; value: root.accessibleRole },
        Connections {
            target: root.frame ? root.frame.Keys : null
            function onPressed(event) { event.accepted = DesktopKeys.scrolls(event, root.frame) }
        }
    ]

    onOpened: Qt.callLater(root.takeFocus)

    /** The control that gets the focus when the popup opens, or null for none. */
    function firstControl() { return root.firstStopIn(root.contentItem) }

    /** The first Tab stop in `item`, or null. */
    function firstStopIn(item) {
        const stop = item ? item.nextItemInFocusChain() : null
        return stop && stop !== item && DesktopKeys.holds(item, stop) ? stop : null
    }

    function takeFocus() {
        if (!root.opened || !root.focus || DesktopKeys.holds(root.contentItem, root.contentItem.Window.activeFocusItem)) return
        const control = root.firstControl()
        if (!control) return
        if (typeof control.focusInput === "function") control.focusInput()
        else control.forceActiveFocus(Qt.PopupFocusReason)
    }
}
