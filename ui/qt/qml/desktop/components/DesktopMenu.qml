import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Popup menu/dropdown. `model` holds {id, label, icon, shortcut, enabled, danger, separator}
 * entries or plain strings; choosing an entry emits `triggered(id)`.
 */
Popup {
    id: root
    property var model: []
    property int itemHeight: 30

    signal triggered(string id)

    readonly property int itemCount: model ? model.length : 0
    readonly property alias listView: list

    width: 220
    padding: 4
    focus: true
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.md
    }

    function entry(option) {
        if (option === null || option === undefined) return ({ id: "", label: "", separator: true })
        if (typeof option === "string") return ({ id: option, label: option })
        return option
    }

    function entryId(option, index) {
        const item = entry(option)
        return String(item.id !== undefined ? item.id : (item.label !== undefined ? item.label : index))
    }

    function entryLabel(option) {
        return String(entry(option).label || "")
    }

    function entryEnabled(option) {
        const item = entry(option)
        return item.enabled !== false && item.separator !== true
    }

    function showAt(parentX, parentY) {
        x = parentX
        y = parentY
        open()
    }

    function triggerIndex(index) {
        if (index < 0 || index >= itemCount) return
        const option = model[index]
        if (!entryEnabled(option)) return
        const id = entryId(option, index)
        root.close()
        root.triggered(id)
    }

    function firstEnabledIndex() {
        for (let i = 0; i < itemCount; ++i) if (entryEnabled(model[i])) return i
        return 0
    }

    contentItem: FocusScope {
        id: menuFocus
        focus: true
        implicitHeight: list.contentHeight
        ListView {
            id: list
            anchors.fill: parent
            clip: true
            spacing: 2
            model: root.model
            boundsBehavior: Flickable.StopAtBounds
            delegate: Item {
                readonly property var item: root.entry(modelData)
                readonly property bool isSeparator: item.separator === true
                readonly property bool isEnabled: root.entryEnabled(modelData)
                width: list.width
                height: isSeparator ? 9 : root.itemHeight
                Rectangle {
                    visible: parent.isSeparator
                    anchors.verticalCenter: parent.verticalCenter
                    x: 6
                    width: parent.width - 12
                    height: 1
                    color: DesktopTheme.color.border
                }
                Rectangle {
                    visible: !parent.isSeparator
                    anchors.fill: parent
                    radius: DesktopTheme.radius.sm
                    color: index === list.currentIndex && parent.isEnabled ? DesktopTheme.color.highlight
                        : (entryMouse.containsMouse && parent.isEnabled ? DesktopTheme.color.secondary : "transparent")
                    DesktopIcon {
                        id: menuIcon
                        visible: parent.visible && parent.parent.item.icon !== undefined && String(parent.parent.item.icon).length > 0
                        x: 8
                        anchors.verticalCenter: parent.verticalCenter
                        name: parent.parent.item.icon !== undefined ? String(parent.parent.item.icon) : ""
                        size: 13
                        color: parent.parent.item.danger === true ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                    }
                    DesktopText {
                        anchors.left: menuIcon.visible ? menuIcon.right : parent.left
                        anchors.leftMargin: menuIcon.visible ? 8 : 10
                        anchors.right: shortcutLabel.left
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.entryLabel(modelData)
                        typeRole: DesktopTheme.text.bodySm
                        color: parent.parent.item.danger === true ? DesktopTheme.color.destructive
                            : (parent.parent.isEnabled ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
                        elide: Text.ElideRight
                    }
                    DesktopText {
                        id: shortcutLabel
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        visible: parent.parent.item.shortcut !== undefined && String(parent.parent.item.shortcut).length > 0
                        text: parent.parent.item.shortcut !== undefined ? String(parent.parent.item.shortcut) : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                    MouseArea {
                        id: entryMouse
                        anchors.fill: parent
                        enabled: parent.parent.isEnabled
                        hoverEnabled: true
                        onClicked: root.triggerIndex(index)
                    }
                }
            }
        }
        Keys.onPressed: function(event) {
            const count = root.itemCount
            let next = list.currentIndex
            if (event.key === Qt.Key_Down) {
                for (let step = 0; step < count; ++step) {
                    next = (next + 1 + count) % count
                    if (root.entryEnabled(root.model[next])) break
                }
                list.currentIndex = next
                event.accepted = true
            } else if (event.key === Qt.Key_Up) {
                for (let step = 0; step < count; ++step) {
                    next = (next - 1 + count) % count
                    if (root.entryEnabled(root.model[next])) break
                }
                list.currentIndex = next
                event.accepted = true
            } else if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
                root.triggerIndex(list.currentIndex)
                event.accepted = true
            } else if (event.key === Qt.Key_Escape) {
                root.close()
                event.accepted = true
            }
        }
    }

    onOpened: {
        height = Math.min(320, Math.max(1, itemCount) * 32 + 12)
        list.currentIndex = firstEnabledIndex()
        Qt.callLater(function() { menuFocus.forceActiveFocus() })
    }
}
