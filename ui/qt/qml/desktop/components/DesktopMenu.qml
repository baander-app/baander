import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Popup menu. `model` holds {id, label, icon, shortcut, enabled, danger, separator, submenu}
 * entries or plain strings; choosing a leaf entry emits `triggered(id)`. An entry with a
 * `submenu` array opens that list beside the main list and emits its leaf id when chosen.
 */
Popup {
    id: root
    property var model: []
    property int itemHeight: 32
    property int submenuWidth: 200
    property real baseWidth: 220
    property real baseHeight: 0
    property int submenuIndex: -1
    property var submenuModel: []
    property int submenuCurrentIndex: 0

    readonly property int itemCount: model ? model.length : 0
    readonly property int submenuCount: submenuModel ? submenuModel.length : 0
    readonly property bool submenuOpen: submenuIndex >= 0 && submenuCount > 0
    readonly property alias listView: list
    readonly property alias submenuListView: submenuList

    signal triggered(string id)

    width: 220
    padding: 4
    focus: true
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.sm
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

    function entrySubmenu(option) {
        const item = entry(option)
        let source = Array.isArray(item.submenu) ? item.submenu
            : (Array.isArray(item.children) ? item.children : null)
        if (source === null && item.submenu !== undefined && item.submenu !== null
                && typeof item.submenu.length === "number") source = item.submenu
        if (source === null && item.children !== undefined && item.children !== null
                && typeof item.children.length === "number") source = item.children
        if (source === null) return []
        const list = []
        for (let i = 0; i < source.length; ++i) list.push(source[i])
        return list
    }

    function firstEnabledIndexFor(entries) {
        const count = entries ? entries.length : 0
        for (let i = 0; i < count; ++i) if (root.entryEnabled(entries[i])) return i
        return 0
    }

    function showAt(parentX, parentY) {
        root.baseWidth = root.width
        x = parentX
        y = parentY
        open()
    }

    function updateSubmenuSize() {
        if (!root.submenuOpen) {
            root.width = root.baseWidth
            root.height = root.baseHeight
            return
        }
        root.width = root.baseWidth + 4 + root.submenuWidth
        const mainHeight = Math.min(360, Math.max(1, root.itemCount) * root.itemHeight + 12)
        const submenuHeight = Math.min(360, Math.max(1, root.submenuCount) * root.itemHeight + 12)
        root.height = Math.max(mainHeight, submenuHeight)
    }

    function openSubmenu(index) {
        if (index < 0 || index >= root.itemCount) return
        const entries = root.entrySubmenu(root.model[index])
        if (entries.length === 0) return
        if (root.submenuIndex === index && root.submenuModel === entries) return
        root.submenuIndex = index
        root.submenuModel = entries
        root.submenuCurrentIndex = root.firstEnabledIndexFor(entries)
        submenuList.currentIndex = root.submenuCurrentIndex
        root.updateSubmenuSize()
    }

    function closeSubmenu() {
        if (!root.submenuOpen && root.submenuIndex < 0) return
        root.submenuIndex = -1
        root.submenuModel = []
        root.submenuCurrentIndex = 0
        submenuList.currentIndex = 0
        root.width = root.baseWidth
        root.height = root.baseHeight
    }

    function triggerIndex(index) {
        if (index < 0 || index >= root.itemCount) return
        const option = root.model[index]
        if (!root.entryEnabled(option)) return
        const entries = root.entrySubmenu(option)
        if (entries.length > 0) {
            root.openSubmenu(index)
            return
        }
        const id = root.entryId(option, index)
        root.close()
        root.triggered(id)
    }

    function triggerSubmenuIndex(index) {
        if (index < 0 || index >= root.submenuCount) return
        const option = root.submenuModel[index]
        if (!root.entryEnabled(option)) return
        const id = root.entryId(option, index)
        root.close()
        root.triggered(id)
    }

    function moveActive(delta) {
        const target = root.submenuOpen ? submenuList : list
        const entries = root.submenuOpen ? root.submenuModel : root.model
        const count = entries ? entries.length : 0
        if (count === 0) return
        let next = target.currentIndex
        for (let step = 0; step < count; ++step) {
            next = (next + delta + count) % count
            if (root.entryEnabled(entries[next])) {
                target.currentIndex = next
                target.positionViewAtIndex(next, ListView.Contain)
                if (target === submenuList) root.submenuCurrentIndex = next
                return
            }
        }
    }

    function entryComponent() {
        return entryDelegate
    }

    Component {
        id: entryDelegate
        Item {
            readonly property var item: root.entry(modelData)
            readonly property bool isSeparator: item.separator === true
            readonly property bool isEnabled: root.entryEnabled(modelData)
            readonly property var submenuEntries: root.entrySubmenu(modelData)
            readonly property bool hasSubmenu: submenuEntries.length > 0
            readonly property bool isSubmenuList: ListView.view === submenuList
            readonly property bool highlighted: ListView.view
                && ListView.view.currentIndex === index && isEnabled
            readonly property bool hovered: entryMouse.containsMouse && isEnabled
            width: ListView.view ? ListView.view.width : root.width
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
                color: (parent.highlighted || parent.hovered) ? DesktopTheme.color.highlight : "transparent"

                DesktopIcon {
                    id: menuIcon
                    visible: parent.visible && parent.parent.item.icon !== undefined
                        && String(parent.parent.item.icon).length > 0
                    x: 8
                    anchors.verticalCenter: parent.verticalCenter
                    name: parent.parent.item.icon !== undefined ? String(parent.parent.item.icon) : ""
                    size: 16
                    color: parent.parent.item.danger === true ? DesktopTheme.color.destructive
                        : DesktopTheme.color.foreground
                }

                DesktopText {
                    anchors.left: menuIcon.visible ? menuIcon.right : parent.left
                    anchors.leftMargin: menuIcon.visible ? 8 : 10
                    anchors.right: hasSubmenu ? submenuArrow.left : shortcutLabel.left
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.entryLabel(modelData)
                    typeRole: DesktopTheme.text.bodySm
                    color: parent.parent.item.danger === true ? DesktopTheme.color.destructive
                        : (parent.parent.isEnabled ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
                    elide: Text.ElideRight
                }

                DesktopIcon {
                    id: submenuArrow
                    visible: parent.parent.hasSubmenu
                    anchors.right: parent.right
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    name: "chevron-right"
                    size: 14
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    id: shortcutLabel
                    anchors.right: parent.right
                    anchors.rightMargin: 10
                    anchors.verticalCenter: parent.verticalCenter
                    visible: !parent.parent.hasSubmenu && parent.parent.item.shortcut !== undefined
                        && String(parent.parent.item.shortcut).length > 0
                    text: parent.parent.item.shortcut !== undefined ? String(parent.parent.item.shortcut) : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                MouseArea {
                    id: entryMouse
                    anchors.fill: parent
                    enabled: parent.parent.isEnabled
                    hoverEnabled: true
                    onEntered: {
                        ListView.view.currentIndex = index
                        if (parent.parent.isSubmenuList) {
                            root.submenuCurrentIndex = index
                            return
                        }
                        if (parent.parent.hasSubmenu) root.openSubmenu(index)
                        else if (root.submenuOpen) root.closeSubmenu()
                    }
                    onClicked: {
                        if (parent.parent.isSubmenuList) root.triggerSubmenuIndex(index)
                        else root.triggerIndex(index)
                    }
                }
            }
        }
    }

    contentItem: FocusScope {
        id: menuFocus
        focus: true
        implicitHeight: row.implicitHeight

        Row {
            id: row
            anchors.fill: parent
            spacing: 0

            ListView {
                id: list
                objectName: "menuList"
                property bool mainList: true
                width: root.baseWidth - 8
                height: row.height
                clip: true
                spacing: 2
                model: root.model
                boundsBehavior: Flickable.StopAtBounds
                delegate: entryDelegate
            }

            Rectangle {
                visible: root.submenuOpen
                width: visible ? 1 : 0
                height: parent.height
                color: DesktopTheme.color.border
            }

            ListView {
                id: submenuList
                objectName: "menuSubmenuList"
                property bool mainList: false
                width: root.submenuOpen ? root.submenuWidth : 0
                height: row.height
                clip: true
                spacing: 2
                visible: root.submenuOpen
                model: root.submenuModel
                boundsBehavior: Flickable.StopAtBounds
                delegate: entryDelegate
            }
        }

        Keys.onPressed: function(event) {
            if (event.key === Qt.Key_Down) {
                root.moveActive(1)
                event.accepted = true
            } else if (event.key === Qt.Key_Up) {
                root.moveActive(-1)
                event.accepted = true
            } else if (event.key === Qt.Key_Right) {
                if (!root.submenuOpen && list.currentIndex >= 0 && list.currentIndex < root.itemCount) {
                    const entries = root.entrySubmenu(root.model[list.currentIndex])
                    if (entries.length > 0) {
                        root.openSubmenu(list.currentIndex)
                        menuFocus.forceActiveFocus()
                        event.accepted = true
                    }
                }
            } else if (event.key === Qt.Key_Left) {
                if (root.submenuOpen) {
                    root.closeSubmenu()
                    event.accepted = true
                }
            } else if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
                if (root.submenuOpen) root.triggerSubmenuIndex(submenuList.currentIndex)
                else root.triggerIndex(list.currentIndex)
                event.accepted = true
            } else if (event.key === Qt.Key_Escape) {
                if (root.submenuOpen) {
                    root.closeSubmenu()
                } else {
                    root.close()
                }
                event.accepted = true
            }
        }
    }

    onOpened: {
        root.baseWidth = root.width
        root.baseHeight = Math.min(360, Math.max(1, itemCount) * itemHeight + 12)
        height = root.baseHeight
        root.submenuIndex = -1
        root.submenuModel = []
        submenuList.currentIndex = 0
        list.currentIndex = root.firstEnabledIndexFor(root.model)
        Qt.callLater(function() { menuFocus.forceActiveFocus() })
    }
    onClosed: {
        root.submenuIndex = -1
        root.submenuModel = []
        if (root.baseWidth > 0) root.width = root.baseWidth
        if (root.baseHeight > 0) root.height = root.baseHeight
    }
}
