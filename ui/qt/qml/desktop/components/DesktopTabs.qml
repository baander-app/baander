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

    readonly property int count: model ? model.length : 0
    property alias repeater: tabRepeater

    signal tabSelected(string key)

    implicitWidth: tabRow.implicitWidth
    implicitHeight: 34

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

    Row {
        id: tabRow
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        spacing: 2

        Repeater {
            id: tabRepeater
            model: root.model
            delegate: DesktopButton {
                readonly property string key: String(modelData.key !== undefined ? modelData.key : modelData)
                objectName: "tab-" + key
                text: String(modelData.label !== undefined ? modelData.label : key)
                iconName: modelData.icon !== undefined ? String(modelData.icon) : ""
                size: "sm"
                horizontalPaddingOverride: root.compact ? 6 : -1
                variant: root.currentKey === key ? "secondary" : "ghost"
                checkable: false
                onClicked: root.select(key)
            }
        }
    }
}
