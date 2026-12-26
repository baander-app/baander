import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Stacked toast notifications in the bottom right corner of the desktop shell, or in the top right one of what covers
 * it, where the bottom has controls. One can offer an action. An error stays until it is closed; the others leave by
 * themselves, but not while the pointer or the keyboard focus is on one of them.
 */
Item {
    id: root
    /** There can be more while errors are among them, which only an error over `maxErrors` pushes out. */
    property int maxToasts: 4
    /** As many as fit in the smallest window. */
    property int maxErrors: 8
    property int toastDuration: 4000
    /** One with a button leaves the time to reach it. */
    property int offerDuration: 8000
    readonly property alias toastModel: toastModel
    readonly property int count: toastModel.count
    /** The function of each toast's button by the toast's key. A ListModel holds no functions. */
    property var actions: ({})
    property int lastKey: 0
    /** What had the focus before a toast, and gets it back from the last one. */
    property Item cameFrom: null

    /** The last toast that had the focus is gone, and what had it before as well. */
    signal focusLost()

    /** `action` runs when the person presses the button named `actionText`. */
    function notify(text, kind, actionText, action) {
        const message = String(text === undefined || text === null ? "" : text);
        if (message.length === 0) return;
        root.Accessible.announce(action ? message + ", " + actionText : message,
            kind === "error" ? Accessible.Assertive : Accessible.Polite);
        // Trying again and failing again is still one error.
        if (kind === "error" && root.shows(message, kind)) return;
        while (toastModel.count >= root.maxToasts) {
            const least = root.leastNeeded(kind);
            if (least < 0) break;
            root.dismissAt(least);
        }
        root.lastKey += 1;
        if (action) root.actions[root.lastKey] = action;
        toastModel.append({
            toastKey: root.lastKey,
            toastText: message,
            toastKind: kind !== undefined && kind !== null ? String(kind) : "info",
            toastAction: action ? String(actionText) : ""
        });
    }

    function shows(text, kind) {
        for (let i = 0; i < toastModel.count; ++i) {
            if (toastModel.get(i).toastText === text && toastModel.get(i).toastKind === kind) return true;
        }
        return false;
    }

    /** The toast that makes room for one of `kind`: the oldest that is no error, or -1 while all are errors that stay. */
    function leastNeeded(kind) {
        for (let i = 0; i < toastModel.count; ++i) {
            if (toastModel.get(i).toastKind !== "error") return i;
        }
        return kind === "error" && toastModel.count >= root.maxErrors ? 0 : -1;
    }

    function dismissAt(index) {
        if (index < 0 || index >= toastModel.count) return;
        const focused = toasts.itemAt(index).activeFocus;
        const cameFrom = root.cameFrom;
        delete root.actions[toastModel.get(index).toastKey];
        toastModel.remove(index);
        if (!focused) return;
        // The focus has fallen to the shell on the way.
        root.cameFrom = cameFrom;
        // After a click the next toast would hold the focus, and with it all of them, without showing it.
        if (toastModel.count > 0 && DesktopKeys.keyboard) toasts.itemAt(Math.min(index, toastModel.count - 1)).closeButton.forceActiveFocus();
        else if (root.cameFrom && root.cameFrom.visible && root.cameFrom.enabled) root.cameFrom.forceActiveFocus();
        else root.focusLost();
    }

    Connections {
        // The layer can be in another window.
        target: stack.Window.window
        function onActiveFocusItemChanged() {
            const item = stack ? stack.Window.activeFocusItem : null;
            if (item && !DesktopKeys.holds(stack, item)) root.cameFrom = item;
        }
    }

    function dismiss(text) {
        for (let i = toastModel.count - 1; i >= 0; --i) {
            if (toastModel.get(i).toastText === text) root.dismissAt(i);
        }
    }

    function act(index) {
        const action = root.actions[toastModel.get(index).toastKey];
        root.dismissAt(index);
        action();
    }

    function clear() {
        toastModel.clear();
        root.actions = {};
    }

    ListModel {
        id: toastModel
        dynamicRoles: true
    }

    Column {
        id: stack
        readonly property bool layered: DesktopToasts.layer !== null
        /** All of them wait, because one that leaves moves the others. */
        readonly property bool held: pointer.hovered || DesktopKeys.holds(stack, stack.Window.activeFocusItem)
        parent: stack.layered ? DesktopToasts.layer : root
        x: stack.parent.width - width - 12
        readonly property real raised: DesktopSelection.barShown ? DesktopSelection.bar.height + 12 : 0
        y: stack.layered ? 12 : stack.parent.height - height - 12 - stack.raised
        spacing: 8

        HoverHandler { id: pointer }

        Repeater {
            id: toasts
            model: toastModel

            delegate: FocusScope {
                id: toastCard
                readonly property alias closeButton: closeButton
                objectName: "desktopToast"
                width: Math.min(380, Math.max(200, stack.parent.width - 24))
                height: Math.max(44, toastContent.implicitHeight + 16)

                Accessible.role: Accessible.Notification
                Accessible.name: toastText

                Keys.onEscapePressed: root.dismissAt(index)

                Timer {
                    interval: toastAction.length > 0 ? root.offerDuration : root.toastDuration
                    running: toastKind !== "error" && !stack.held
                    onTriggered: root.dismissAt(index)
                }

                Rectangle {
                    anchors.fill: parent
                    radius: DesktopTheme.radius.md
                    color: DesktopTheme.color.popover
                    border.color: DesktopTheme.color.border
                    border.width: 1
                }

                Row {
                    id: toastContent
                    x: 12
                    anchors.verticalCenter: parent.verticalCenter
                    width: actionButton.x - 8 - x
                    spacing: 8

                    DesktopIcon {
                        anchors.verticalCenter: parent.verticalCenter
                        name: toastKind === "error" ? "error"
                            : (toastKind === "warning" ? "warning"
                                : (toastKind === "success" ? "check" : "info"))
                        size: 16
                        tone: toastKind === "error" ? "danger"
                            : (toastKind === "warning" ? "warning"
                                : (toastKind === "success" ? "success" : "info"))
                    }

                    DesktopText {
                        width: Math.max(0, parent.width - 24)
                        text: toastText
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.popoverForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                DesktopButton {
                    id: actionButton
                    objectName: "desktopToastAction"
                    x: closeButton.x - (visible ? width + 4 : 0)
                    anchors.verticalCenter: parent.verticalCenter
                    visible: toastAction.length > 0
                    text: toastAction
                    size: "sm"
                    variant: "outline"
                    onClicked: root.act(index)
                }

                DesktopIconButton {
                    id: closeButton
                    anchors.right: parent.right
                    anchors.rightMargin: 6
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "close"
                    tooltip: "Dismiss"
                    accessibleName: "Dismiss: " + toastText
                    size: "iconXs"
                    variant: "ghost"
                    onClicked: root.dismissAt(index)
                }
            }
        }
    }
}
