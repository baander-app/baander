import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Window
import Baander.DesktopTheme

/**
 * Popup menu. `model` holds {id, label, icon, shortcut, enabled, danger, separator, submenu}
 * entries or plain strings; choosing a leaf entry emits `triggered(id)`. An entry with a
 * `submenu` array opens that list beside the main list and emits its leaf id when chosen.
 * An entry with `checked`, true or false, is one of a choice or a switch; the one that is on has a check mark, and the
 * menu stays open, so that the choice shows before the next one. `group` names what it belongs to for a screen reader.
 * An entry with `heading` stands above such a group and cannot be chosen.
 * A menu taller than its window scrolls, with an arrow at each edge that hides entries.
 */
DesktopPopup {
    id: root
    accessibleRole: Accessible.PopupMenu
    property var model: []
    property int itemHeight: DesktopTheme.scaled(32)
    readonly property int separatorHeight: 9
    property int submenuWidth: DesktopTheme.scaled(200)
    /** The width without an open submenu. */
    property real baseWidth: DesktopTheme.scaled(220)
    property real baseHeight: 0
    property int submenuIndex: -1
    /** The entry that stays the current one when its choice changes the model, or -1. */
    property int keptIndex: -1
    property var submenuModel: []
    property int submenuCurrentIndex: 0
    property real baseWindowX: 0
    property real baseWindowY: 0
    /** The point the menu was opened at, in window coordinates. */
    property real openedAtX: 0
    property real openedAtY: 0
    property var windowContent: null
    /** The distance the menu keeps from the edges of its window. */
    readonly property int windowMargin: 8

    readonly property int itemCount: model ? model.length : 0
    readonly property int submenuCount: submenuModel ? submenuModel.length : 0
    readonly property bool submenuOpen: submenuIndex >= 0 && submenuCount > 0
    readonly property alias listView: list
    readonly property alias submenuListView: submenuList

    signal triggered(string id)

    width: root.baseWidth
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
        return item.enabled !== false && item.separator !== true && item.heading !== true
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

    readonly property Item placementParent: root.parent && typeof root.parent.mapToItem === "function"
        ? root.parent : null

    function activeWindowContent() {
        if (!root.placementParent || !root.placementParent.Window) return null;
        const win = root.placementParent.Window.window;
        return win && win.contentItem ? win.contentItem : null;
    }

    function placeInWindow(wx, wy) {
        if (root.placementParent && root.windowContent) {
            const point = root.placementParent.mapFromItem(root.windowContent, wx, wy);
            root.x = Math.round(point.x);
            root.y = Math.round(point.y);
        } else {
            root.x = Math.round(wx);
            root.y = Math.round(wy);
        }
    }

    function showAt(parentX, parentY) {
        root.submenuIndex = -1;
        root.submenuModel = [];
        const content = root.activeWindowContent();
        root.windowContent = content;
        const point = content && root.placementParent
            ? root.placementParent.mapToItem(content, parentX, parentY) : Qt.point(parentX, parentY);
        root.openedAtX = point.x;
        root.openedAtY = point.y;
        root.layOut();
        root.open();
    }

    function heightFor(entries) {
        const count = entries ? entries.length : 0;
        let height = 2 * root.padding + Math.max(0, count - 1) * list.spacing;
        for (let i = 0; i < count; ++i) {
            height += root.entry(entries[i]).separator === true ? root.separatorHeight : root.itemHeight;
        }
        const available = root.windowContent ? root.windowContent.height - 2 * root.windowMargin : 360;
        return Math.min(available, Math.max(root.itemHeight + 2 * root.padding, height));
    }

    /** Sizes the menu for its entries and keeps it inside the window. */
    function layOut() {
        const margin = root.windowMargin;
        const content = root.windowContent;
        let wx = root.openedAtX;
        let wy = root.openedAtY;
        root.baseHeight = root.heightFor(root.model);
        root.width = root.baseWidth;
        root.height = root.baseHeight;
        if (content) {
            const maxX = Math.max(margin, content.width - root.width - margin);
            wx = Math.max(margin, Math.min(wx, maxX));
            if (wy + root.height + margin > content.height) {
                const above = wy - root.height;
                if (above >= margin) wy = above;
                else wy = Math.max(margin, content.height - root.height - margin);
            }
            wy = Math.max(margin, wy);
        }
        root.baseWindowX = wx;
        root.baseWindowY = wy;
        if (root.submenuOpen) root.updateSubmenuSize();
        else root.placeInWindow(wx, wy);
    }

    // An owner may add entries once an answer arrives.
    onModelChanged: if (root.visible) root.layOut()

    function sizeForSubmenu() {
        if (!root.submenuOpen) return { width: root.baseWidth, height: root.baseHeight };
        const mainHeight = root.baseHeight > 0 ? root.baseHeight : root.heightFor(root.model);
        const submenuHeight = root.heightFor(root.submenuModel);
        return {
            width: root.baseWidth + 4 + root.submenuWidth,
            height: Math.max(mainHeight, submenuHeight)
        };
    }

    function updateSubmenuSize() {
        const size = root.sizeForSubmenu();
        root.width = size.width;
        root.height = size.height;
        if (root.windowContent) {
            const margin = root.windowMargin;
            let wx = root.baseWindowX;
            let wy = root.baseWindowY;
            if (root.submenuOpen) {
                wx = Math.min(wx, Math.max(margin, root.windowContent.width - root.width - margin));
                wy = Math.min(wy, Math.max(margin, root.windowContent.height - root.height - margin));
            }
            wx = Math.max(margin, wx);
            wy = Math.max(margin, wy);
            root.placeInWindow(wx, wy);
        }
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
        root.focusEntry()
    }

    function closeSubmenu() {
        if (!root.submenuOpen && root.submenuIndex < 0) return
        root.submenuIndex = -1
        root.submenuModel = []
        root.submenuCurrentIndex = 0
        submenuList.currentIndex = 0
        root.updateSubmenuSize()
        root.focusEntry()
    }

    /** The current entry holds the focus, so that a reader hears it. */
    function focusEntry() {
        const view = root.submenuOpen ? submenuList : list
        view.forceActiveFocus()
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
        if (root.entry(option).checked === undefined) root.close()
        else root.keptIndex = index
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
                root.keptIndex = -1
                target.currentIndex = next
                // The entry after it too, so the scroll arrow does not cover the current one.
                target.positionViewAtIndex(Math.max(0, Math.min(count - 1, next + delta)), ListView.Contain)
                target.positionViewAtIndex(next, ListView.Contain)
                if (target === submenuList) root.submenuCurrentIndex = next
                return
            }
        }
    }

    component ScrollArrow: Rectangle {
        id: arrow
        property ListView view: null
        property bool up: false

        x: arrow.view ? arrow.view.x : 0
        y: arrow.up || !arrow.view ? 0 : arrow.view.height - arrow.height
        width: arrow.view ? arrow.view.width : 0
        height: 22
        visible: arrow.view !== null && arrow.view.visible && arrow.view.contentHeight > arrow.view.height
            && (arrow.up ? !arrow.view.atYBeginning : !arrow.view.atYEnd)
        gradient: Gradient {
            GradientStop { position: 0.5; color: DesktopTheme.color.popover }
            GradientStop {
                position: arrow.up ? 1 : 0
                color: Qt.rgba(DesktopTheme.color.popover.r, DesktopTheme.color.popover.g, DesktopTheme.color.popover.b, 0)
            }
        }

        DesktopIcon {
            anchors.centerIn: parent
            name: arrow.up ? "chevron-up" : "chevron-down"
            size: 14
            tone: "muted"
        }
    }

    function entryComponent() {
        return entryDelegate
    }

    // The way to an open submenu can lead across other entries.
    Timer {
        id: submenuPause
        interval: 150
        onTriggered: {
            if (!root.opened || list.currentIndex < 0) return
            if (root.entrySubmenu(root.model[list.currentIndex]).length > 0) {
                if (!root.submenuOpen || root.submenuIndex !== list.currentIndex) root.openSubmenu(list.currentIndex)
            } else if (root.submenuOpen) {
                root.closeSubmenu()
            }
        }
    }

    Component {
        id: entryDelegate
        Item {
            id: entryItem
            readonly property var item: root.entry(modelData)
            readonly property bool isSeparator: item.separator === true
            readonly property bool isHeading: item.heading === true
            readonly property bool checkable: item.checked !== undefined
            readonly property bool isChecked: item.checked === true
            readonly property bool isEnabled: root.entryEnabled(modelData)
            readonly property var submenuEntries: root.entrySubmenu(modelData)
            readonly property bool hasSubmenu: submenuEntries.length > 0
            readonly property bool isSubmenuList: ListView.view === submenuList
            readonly property bool highlighted: ListView.view
                && ListView.view.currentIndex === index && isEnabled
            readonly property bool hovered: entryMouse.containsMouse && isEnabled
            readonly property bool pointed: highlighted || hovered
            readonly property color secondaryColor: pointed
                ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
            readonly property color dangerColor: pointed ? DesktopTheme.color.stateDestructive : DesktopTheme.color.destructive
            width: ListView.view ? ListView.view.width : root.width
            height: isSeparator ? root.separatorHeight : root.itemHeight
            enabled: isEnabled
            Accessible.role: isSeparator ? Accessible.Separator : isHeading ? Accessible.StaticText : Accessible.MenuItem
            Accessible.name: root.entryLabel(modelData)
            Accessible.description: [item.group, item.shortcut].filter(part => part !== undefined).join(", ")
            Accessible.checkable: checkable
            Accessible.checked: isChecked
            Accessible.focusable: isEnabled
            Accessible.expandable: hasSubmenu
            Accessible.expanded: hasSubmenu && root.submenuOpen && root.submenuIndex === index
            Accessible.onPressAction: isSubmenuList ? root.triggerSubmenuIndex(index) : root.triggerIndex(index)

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
                color: parent.isChecked ? DesktopTheme.color.selected : parent.pointed ? DesktopTheme.color.hover : "transparent"

                DesktopFocusRing {
                    control: entryItem
                    controlRadius: parent.radius
                    inset: true
                }

                DesktopIcon {
                    id: menuIcon
                    visible: parent.visible && parent.parent.item.icon !== undefined
                        && String(parent.parent.item.icon).length > 0
                    x: 8
                    anchors.verticalCenter: parent.verticalCenter
                    name: parent.parent.item.icon !== undefined ? String(parent.parent.item.icon) : ""
                    size: 16
                    tone: !parent.parent.isEnabled ? "muted"
                        : (parent.parent.item.danger === true ? "danger" : "default")
                    color: tone === "danger" ? parent.parent.dangerColor : toneColor
                }

                DesktopText {
                    anchors.left: menuIcon.visible ? menuIcon.right : parent.left
                    anchors.leftMargin: menuIcon.visible ? 8 : 10
                    anchors.right: hasSubmenu ? submenuArrow.left : entryItem.isChecked ? checkMark.left : shortcutLabel.left
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.entryLabel(modelData)
                    Accessible.ignored: true
                    typeRole: entryItem.isHeading ? DesktopTheme.text.label : DesktopTheme.text.bodySm
                    color: !parent.parent.isEnabled ? DesktopTheme.color.mutedForeground
                        : (parent.parent.item.danger === true ? parent.parent.dangerColor
                            : DesktopTheme.color.foreground)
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
                    color: parent.parent.secondaryColor
                }

                DesktopIcon {
                    id: checkMark
                    objectName: "menuCheckMark"
                    visible: entryItem.isChecked
                    anchors.right: parent.right
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    name: "check"
                    size: 14
                    color: DesktopTheme.color.stateAccentText
                }

                DesktopText {
                    id: shortcutLabel
                    anchors.right: parent.right
                    anchors.rightMargin: 10
                    anchors.verticalCenter: parent.verticalCenter
                    visible: !parent.parent.hasSubmenu && parent.parent.item.shortcut !== undefined
                        && String(parent.parent.item.shortcut).length > 0
                    text: parent.parent.item.shortcut !== undefined ? String(parent.parent.item.shortcut) : ""
                    Accessible.ignored: true
                    typeRole: DesktopTheme.text.caption
                    color: parent.parent.secondaryColor
                }

                MouseArea {
                    id: entryMouse
                    anchors.fill: parent
                    enabled: parent.parent.isEnabled
                    hoverEnabled: true
                    cursorShape: Qt.PointingHandCursor
                    onEntered: {
                        // A new model has other entries below a pointer that rests.
                        if (root.keptIndex !== index) root.keptIndex = -1
                        entryItem.ListView.view.currentIndex = index
                        if (entryItem.isSubmenuList) {
                            submenuPause.stop()
                            root.submenuCurrentIndex = index
                            list.currentIndex = root.submenuIndex
                        } else {
                            submenuPause.restart()
                        }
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
                focus: true
                keyNavigationEnabled: false
                width: root.baseWidth - 8
                height: row.height
                clip: true
                spacing: 2
                model: root.model
                boundsBehavior: Flickable.StopAtBounds
                delegate: entryDelegate
                onModelChanged: {
                    if (root.keptIndex < 0) return
                    list.currentIndex = root.keptIndex
                    list.positionViewAtIndex(root.keptIndex, ListView.Contain)
                    Qt.callLater(root.focusEntry)
                }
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
                keyNavigationEnabled: false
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

        ScrollArrow { objectName: "menuMoreAbove"; view: list; up: true }
        ScrollArrow { objectName: "menuMoreBelow"; view: list }
        ScrollArrow { objectName: "submenuMoreAbove"; view: submenuList; up: true }
        ScrollArrow { objectName: "submenuMoreBelow"; view: submenuList }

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
                        event.accepted = true
                    }
                }
            } else if (event.key === Qt.Key_Left) {
                if (root.submenuOpen) {
                    root.closeSubmenu()
                    event.accepted = true
                }
            } else if (DesktopKeys.presses(event)) {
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
        root.submenuIndex = -1
        root.submenuModel = []
        root.keptIndex = -1
        submenuList.currentIndex = 0
        list.currentIndex = root.firstEnabledIndexFor(root.model)
        Qt.callLater(root.focusEntry)
    }
    onClosed: {
        root.submenuIndex = -1
        root.submenuModel = []
        if (root.baseWidth > 0) root.width = root.baseWidth
        if (root.baseHeight > 0) root.height = root.baseHeight
    }
}
