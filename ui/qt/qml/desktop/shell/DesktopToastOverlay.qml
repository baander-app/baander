import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Stacked toast notifications anchored to the top-right of the desktop shell. */
Item {
    id: root
    property int maxToasts: 4
    property int toastDuration: 4000
    readonly property alias toastModel: toastModel
    readonly property int count: toastModel.count

    function notify(text, kind) {
        const message = String(text === undefined || text === null ? "" : text);
        if (message.length === 0) return;
        while (toastModel.count >= root.maxToasts) toastModel.remove(0);
        toastModel.append({
            toastText: message,
            toastKind: kind !== undefined && kind !== null ? String(kind) : "info"
        });
    }

    function dismissAt(index) {
        if (index >= 0 && index < toastModel.count) toastModel.remove(index);
    }

    function dismiss(text) {
        for (let i = toastModel.count - 1; i >= 0; --i) {
            if (toastModel.get(i).toastText === text) toastModel.remove(i);
        }
    }

    function clear() { toastModel.clear(); }

    ListModel {
        id: toastModel
        dynamicRoles: true
    }

    Column {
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
                width: Math.min(380, Math.max(200, root.width - 24))
                height: Math.max(44, toastContent.implicitHeight + 16)
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.popover
                border.color: DesktopTheme.color.border
                border.width: 1
                z: 1000

                Timer {
                    interval: root.toastDuration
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
                    y: 8
                    width: parent.width - 48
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

                DesktopIconButton {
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
