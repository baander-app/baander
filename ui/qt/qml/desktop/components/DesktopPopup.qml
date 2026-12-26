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
        },
        Connections {
            target: root.visible ? root.contentItem.Window : null
            function onActiveFocusItemChanged() {
                const focused = root.contentItem.Window.activeFocusItem
                if (DesktopKeys.holds(root.contentItem, focused)) root.held = focused
            }
        }
    ]
    /** The last control in it that had the focus. */
    property Item held: null

    onOpened: Qt.callLater(root.takeFocus)
    // Opened again it starts where it did the first time, and not on the button that closed it.
    onClosed: {
        for (let item = root.held; item && item !== root.frame; item = item.parent) item.focus = false
        root.held = null
    }

    /** The control that gets the focus when the popup opens, or null for none. */
    function firstControl() { return root.firstStopIn(root.contentItem) }

    /** The first Tab stop in `item`, or null. */
    function firstStopIn(item) {
        const stop = item ? item.nextItemInFocusChain() : null
        return stop && stop !== item && DesktopKeys.holds(item, stop) ? stop : null
    }

    function takeFocus() {
        if (!root.opened || !root.focus) return
        const focused = root.contentItem.Window.activeFocusItem
        if (focused === root.contentItem || !DesktopKeys.holds(root.contentItem, focused)) root.focusFirst()
    }

    function focusFirst() {
        const control = root.firstControl()
        if (!control) return
        if (typeof control.focusInput === "function") control.focusInput()
        else control.forceActiveFocus(Qt.PopupFocusReason)
    }
}
