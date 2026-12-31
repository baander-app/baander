import QtQuick
import Baander.DesktopTheme

/**
 * Tabs as words, with a line below the open one. `model` holds {key, label} entries; `currentKey` mirrors the
 * selected tab and selecting emits `tabSelected(key)`. Tabs without room beside the others go on in another row, so
 * the height follows from the width. The first word stands at the left edge, and its button reaches past that.
 */
FocusScope {
    id: root
    property var model: []
    property string currentKey: ""
    property bool compact: false
    property bool contextMenuEnabled: false

    readonly property int count: model ? model.length : 0
    readonly property int padding: root.compact ? 8 : 10
    property alias repeater: tabRepeater

    signal tabSelected(string key)
    signal tabContextRequested(int index, string key, var source, real x, real y)

    Accessible.role: Accessible.PageTabList

    implicitWidth: {
        let wide = -root.padding;
        for (let i = 0; i < tabRepeater.count; ++i) wide += tabRepeater.itemAt(i)?.implicitWidth ?? 0;
        return Math.max(0, wide);
    }
    implicitHeight: Math.max(DesktopTheme.scaled(32), tabFlow.height)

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

    Flow {
        id: tabFlow
        x: -root.padding
        width: root.width + root.padding

        ArrowGroup {}

        Repeater {
            id: tabRepeater
            model: root.model
            delegate: DesktopButton {
                id: tabButton
                readonly property string key: String(modelData.key !== undefined ? modelData.key : modelData)
                readonly property bool open: root.currentKey === tabButton.key
                readonly property Item openLine: openLine
                objectName: "tab-" + key
                text: String(modelData.label !== undefined ? modelData.label : key)
                size: "md"
                width: Math.min(implicitWidth, tabFlow.width)
                typeRoleOverride: root.compact ? DesktopTheme.text.caption : DesktopTheme.text.bodySm
                fontWeightOverride: tabButton.open ? DesktopTheme.font.weightSemiBold : -1
                horizontalPaddingOverride: root.padding
                variant: "ghost"
                foregroundOverride: tabButton.open || tabButton.hovered ? null : DesktopTheme.color.mutedForeground
                Accessible.role: Accessible.PageTab
                Accessible.selectable: true
                Accessible.selected: tabButton.open
                rightClickEnabled: root.contextMenuEnabled
                onClicked: root.select(key)
                onContextMenuRequested: function(x, y) {
                    root.tabContextRequested(index, key, tabButton, x, y)
                }

                Rectangle {
                    id: openLine
                    visible: tabButton.open
                    x: root.padding
                    anchors.bottom: parent.bottom
                    width: tabButton.width - 2 * root.padding
                    height: 2
                    color: DesktopTheme.color.accentText
                }
            }
        }
    }
}
