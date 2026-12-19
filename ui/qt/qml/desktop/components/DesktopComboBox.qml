import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Select/combobox. `options` is a list of strings or {label, value, disabled} objects;
 * `value` is the selected value and selecting emits `optionSelected(string value)`.
 */
FocusScope {
    id: root
    property var options: []
    property string value: ""
    property string placeholderText: "Select..."
    property string label: ""

    readonly property int optionCount: options ? options.length : 0
    property alias popup: popup
    readonly property int currentIndex: indexOfValue(value)
    readonly property string currentLabel: currentIndex >= 0 ? optionLabel(options[currentIndex]) : ""

    signal optionSelected(string value)

    implicitWidth: 200
    implicitHeight: (label.length > 0 ? labelText.implicitHeight + 4 : 0) + 34
    activeFocusOnTab: true

    function optionValue(option) {
        if (option === null || option === undefined) return ""
        if (typeof option === "string") return option
        if (typeof option === "number") return String(option)
        return option.value !== undefined ? String(option.value) : String(option.label || "")
    }

    function optionLabel(option) {
        if (option === null || option === undefined) return ""
        if (typeof option === "string") return option
        if (typeof option === "number") return String(option)
        return String(option.label !== undefined ? option.label : option.value || "")
    }

    function optionDisabled(option) {
        return option !== null && typeof option === "object" && option.disabled === true
    }

    function indexOfValue(selected) {
        for (let i = 0; i < optionCount; ++i) {
            if (optionValue(options[i]) === selected) return i
        }
        return -1
    }

    function open() {
        if (popup.opened || optionCount === 0) return
        popup.open()
    }

    function close() { popup.close() }

    function selectIndex(index) {
        if (index < 0 || index >= optionCount) return
        if (optionDisabled(options[index])) return
        root.value = optionValue(options[index])
        root.optionSelected(root.value)
        root.close()
        root.forceActiveFocus()
    }

    DesktopText {
        id: labelText
        x: 0
        y: 0
        width: parent.width
        visible: root.label.length > 0
        text: root.label
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    Rectangle {
        id: trigger
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: 34
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.background
        border.width: root.activeFocus || popup.opened ? 2 : 1
        border.color: root.activeFocus || popup.opened ? DesktopTheme.color.ring : DesktopTheme.color.inputBoundary

        DesktopText {
            anchors.left: parent.left
            anchors.leftMargin: 10
            anchors.right: chevron.left
            anchors.rightMargin: 6
            anchors.verticalCenter: parent.verticalCenter
            text: root.currentLabel.length > 0 ? root.currentLabel : root.placeholderText
            typeRole: DesktopTheme.text.bodySm
            color: root.currentLabel.length > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        DesktopIcon {
            id: chevron
            anchors.right: parent.right
            anchors.rightMargin: 10
            anchors.verticalCenter: parent.verticalCenter
            name: "chevron-down"
            size: 12
            color: DesktopTheme.color.mutedForeground
        }

        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            enabled: root.enabled
            cursorShape: Qt.PointingHandCursor
            onClicked: {
                root.forceActiveFocus()
                if (popup.opened) root.close()
                else root.open()
            }
        }
    }

    Popup {
        id: popup
        x: 0
        y: root.height + 4
        width: root.width
        padding: 4
        focus: true
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.md
        }
        contentItem: FocusScope {
            id: popupFocus
            focus: true
            implicitHeight: list.contentHeight
            ListView {
                id: list
                anchors.fill: parent
                clip: true
                spacing: 2
                model: root.options
                boundsBehavior: Flickable.StopAtBounds
                delegate: Rectangle {
                    width: list.width
                    height: 30
                    radius: DesktopTheme.radius.sm
                    color: index === list.currentIndex ? DesktopTheme.color.highlight
                        : (itemMouse.containsMouse ? DesktopTheme.color.secondary : "transparent")
                    opacity: root.optionDisabled(modelData) ? 0.45 : 1.0
                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 8
                        anchors.right: parent.right
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.optionLabel(modelData)
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                    }
                    MouseArea {
                        id: itemMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        onClicked: root.selectIndex(index)
                    }
                }
            }
            Keys.onPressed: function(event) {
                const count = root.optionCount;
                if (event.key === Qt.Key_Down) {
                    list.currentIndex = Math.min(count - 1, list.currentIndex + 1);
                    event.accepted = true;
                } else if (event.key === Qt.Key_Up) {
                    list.currentIndex = Math.max(0, list.currentIndex - 1);
                    event.accepted = true;
                } else if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
                    root.selectIndex(list.currentIndex >= 0 ? list.currentIndex : 0);
                    event.accepted = true;
                } else if (event.key === Qt.Key_Escape) {
                    root.close();
                    event.accepted = true;
                }
            }
        }
        onOpened: {
            list.currentIndex = root.currentIndex;
            popup.height = Math.min(240, Math.max(1, root.optionCount) * 32 + 12)
            Qt.callLater(function() { popupFocus.forceActiveFocus() })
        }
        onClosed: {
            if (root.activeFocus) root.forceActiveFocus()
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Down || event.key === Qt.Key_Up
                || event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            if (popup.opened) popup.close()
            else root.open()
            event.accepted = true
        } else if (event.key === Qt.Key_Escape) {
            root.close()
            event.accepted = true
        }
    }
}
