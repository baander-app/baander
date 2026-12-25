import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Stacked toast notifications anchored to the top-right of the desktop shell, or of what covers it. One can offer an action. */
Item {
    id: root
    property int maxToasts: 4
    property int toastDuration: 4000
    /** One with a button leaves the time to reach it. */
    property int offerDuration: 8000
    readonly property alias toastModel: toastModel
    readonly property int count: toastModel.count
    /** The function of each toast's button by the toast's key. A ListModel holds no functions. */
    property var actions: ({})
    property int lastKey: 0

    /** `action` runs when the person presses the button named `actionText`. */
    function notify(text, kind, actionText, action) {
        const message = String(text === undefined || text === null ? "" : text);
        if (message.length === 0) return;
        while (toastModel.count >= root.maxToasts) root.dismissAt(0);
        root.lastKey += 1;
        if (action) root.actions[root.lastKey] = action;
        toastModel.append({
            toastKey: root.lastKey,
            toastText: message,
            toastKind: kind !== undefined && kind !== null ? String(kind) : "info",
            toastAction: action ? String(actionText) : ""
        });
        root.Accessible.announce(action ? message + ", " + actionText : message,
            kind === "error" ? Accessible.Assertive : Accessible.Polite);
    }

    function dismissAt(index) {
        if (index < 0 || index >= toastModel.count) return;
        delete root.actions[toastModel.get(index).toastKey];
        toastModel.remove(index);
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
        parent: DesktopToasts.layer !== null ? DesktopToasts.layer : root
        anchors.top: parent.top
        anchors.right: parent.right
        anchors.topMargin: 12
        anchors.rightMargin: 12
        spacing: 8

        Repeater {
            model: toastModel

            delegate: Rectangle {
                id: toastCard
                objectName: "desktopToast"
                width: Math.min(380, Math.max(200, stack.parent.width - 24))
                height: Math.max(44, toastContent.implicitHeight + 16)
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.popover
                border.color: DesktopTheme.color.border
                border.width: 1
                z: 1000

                Accessible.role: Accessible.Notification
                Accessible.name: toastText

                Timer {
                    interval: toastAction.length > 0 ? root.offerDuration : root.toastDuration
                    running: true
                    onTriggered: root.dismissAt(index)
                }

                Rectangle {
                    anchors.left: parent.left
                    anchors.top: parent.top
                    anchors.bottom: parent.bottom
                    width: 3
                    radius: 1.5
                    color: toastKind === "error" ? DesktopTheme.color.destructive
                        : (toastKind === "success" ? DesktopTheme.color.success
                        : (toastKind === "warning" ? DesktopTheme.color.warning : DesktopTheme.color.primary))
                }

                Row {
                    id: toastContent
                    x: 14
                    anchors.verticalCenter: parent.verticalCenter
                    width: actionButton.x - 8 - x
                    spacing: 8

                    DesktopIcon {
                        anchors.verticalCenter: parent.verticalCenter
                        name: toastKind === "error" ? "error"
                            : (toastKind === "warning" ? "warning"
                                : (toastKind === "success" ? "check" : "info"))
                        size: 14
                        tone: toastKind === "error" ? "danger"
                            : (toastKind === "warning" ? "warning"
                                : (toastKind === "success" ? "success" : "info"))
                    }

                    DesktopText {
                        width: Math.max(0, parent.width - 22)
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
                    size: "iconXs"
                    variant: "ghost"
                    onClicked: root.dismissAt(index)
                }
            }
        }
    }
}
