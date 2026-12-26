import QtQuick
import Baander.DesktopTheme

/**
 * Horizontal tab strip. `model` holds {key, label, icon} entries; `currentKey` mirrors the
 * selected tab and selecting emits `tabSelected(key)`.
 */
FocusScope {
    id: root
    property var model: []
    property string currentKey: ""
    property bool compact: false
    property bool contextMenuEnabled: false

    readonly property int count: model ? model.length : 0
    property alias repeater: tabRepeater

    signal tabSelected(string key)
    signal tabContextRequested(int index, string key, var source, real x, real y)

    Accessible.role: Accessible.PageTabList

    implicitWidth: tabRow.implicitWidth
    implicitHeight: DesktopTheme.scaled(32)

    function select(key) {
        if (root.currentKey === key) return
        root.currentKey = key
        root.tabSelected(key)
    }

    function itemAt(index) {
        return tabRepeater.itemAt(index)
    }

    function selectIndex(index) {
        if (index < 0 || index >= root.count) return
        const entry = root.model[index]
        root.select(String(entry.key !== undefined ? entry.key : entry))
    }

    FocusReveal {
        view: tabFlick
        margin: tabFlick.ring
    }

    Flickable {
        id: tabFlick
        // The clip leaves room for the focus ring around the outer tabs.
        readonly property int ring: 3
        anchors.fill: parent
        anchors.leftMargin: -ring
        anchors.rightMargin: -ring
        contentWidth: tabRow.implicitWidth + 2 * ring
        contentHeight: height
        flickableDirection: Flickable.HorizontalFlick
        boundsBehavior: Flickable.StopAtBounds
        interactive: contentWidth > width
        clip: true

        Row {
            id: tabRow
            x: tabFlick.ring
            y: (tabFlick.height - height) / 2
            width: implicitWidth
            spacing: 2

            ArrowGroup {}

            Repeater {
                id: tabRepeater
                model: root.model
                delegate: DesktopButton {
                    id: tabButton
                    readonly property string key: String(modelData.key !== undefined ? modelData.key : modelData)
                    objectName: "tab-" + key
                    text: String(modelData.label !== undefined ? modelData.label : key)
                    iconName: modelData.icon !== undefined ? String(modelData.icon) : ""
                    size: "sm"
                    typeRoleOverride: root.compact ? DesktopTheme.text.caption : null
                    horizontalPaddingOverride: root.compact ? 6 : -1
                    variant: "ghost"
                    checked: root.currentKey === key
                    marked: true
                    foregroundOverride: tabButton.checked || tabButton.hovered ? null : DesktopTheme.color.mutedForeground
                    checkable: false
                    Accessible.role: Accessible.PageTab
                    Accessible.selectable: true
                    Accessible.selected: tabButton.checked
                    rightClickEnabled: root.contextMenuEnabled
                    onClicked: root.select(key)
                    onContextMenuRequested: function(x, y) {
                        root.tabContextRequested(index, key, tabButton, x, y)
                    }
                }
            }
        }
    }
}
