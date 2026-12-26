import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Effects
import Baander.DesktopTheme

/**
 * Select/combobox. `options` is a list of strings or {label, value, disabled} objects;
 * `value` is the selected value and selecting emits `optionSelected(string value)`. Typed letters go to
 * the next option that begins with them, and open a closed list.
 */
FocusScope {
    id: root
    property var options: []
    property string value: ""
    property string placeholderText: "Select..."
    property string label: ""
    /** Names a box without a label. */
    property string accessibleName: ""
    readonly property string spokenName: root.accessibleName.length > 0 ? root.accessibleName : root.label

    readonly property int optionCount: options ? options.length : 0
    property alias popup: popup
    readonly property int currentIndex: indexOfValue(value)
    readonly property string currentLabel: currentIndex >= 0 ? optionLabel(options[currentIndex]) : ""
    readonly property bool opensUpward: popupPlacement.opensUpward
    readonly property int optionHeight: DesktopTheme.scaled(32)
    readonly property int popupGap: 4
    readonly property int windowMargin: 8
    readonly property int popupMaxHeight: 320

    signal optionSelected(string value)

    implicitWidth: 200
    implicitHeight: (label.length > 0 ? labelText.implicitHeight + 4 : 0) + DesktopTheme.scaled(32)
    activeFocusOnTab: true

    Accessible.role: Accessible.ComboBox
    Accessible.name: root.spokenName
    Accessible.description: root.currentLabel.length > 0 ? root.currentLabel : root.placeholderText
    Accessible.expandable: true
    Accessible.expanded: popup.opened
    Accessible.onPressAction: root.toggle()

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

    function toggle() {
        if (popup.opened) root.close()
        else root.open()
    }

    /** The letters typed so far; a pause begins again. */
    property string typed: ""

    Timer {
        id: typingPause
        interval: 1000
        onTriggered: root.typed = ""
    }

    /** Goes to the option that begins with the letters typed so far. False for a key that is no letter. */
    function typeAhead(event) {
        if (event.text.length !== 1 || event.text < " " || event.text === "\x7f"
                || event.modifiers & (Qt.ControlModifier | Qt.AltModifier | Qt.MetaModifier)
                || event.key === Qt.Key_Space && root.typed.length === 0) return false
        root.typed += event.text.toLowerCase()
        typingPause.restart()
        // One letter again and again goes through all options with it.
        const repeated = root.typed.split("").every(letter => letter === root.typed[0])
        const wanted = repeated ? root.typed[0] : root.typed
        const from = Math.max(0, (popup.opened ? list.currentIndex : root.currentIndex) + (repeated ? 1 : 0))
        for (let step = 0; step < root.optionCount; ++step) {
            const index = (from + step) % root.optionCount
            const option = root.options[index]
            if (root.optionDisabled(option) || !root.optionLabel(option).toLowerCase().startsWith(wanted)) continue
            root.open()
            list.currentIndex = index
            break
        }
        return true
    }

    function preferredPopupHeight() {
        const count = Math.max(1, root.optionCount);
        return Math.min(root.popupMaxHeight, count * (root.optionHeight + 2) + 6);
    }

    function updatePopupPlacement() {
        const height = root.preferredPopupHeight();
        const window = root.Window.window;
        if (!window || !window.contentItem) {
            popupPlacement.opensUpward = false;
            popupPlacement.offsetY = root.height + root.popupGap;
            popupPlacement.popupHeight = height;
            popupPlacement.offsetX = 0;
            return;
        }
        const origin = root.mapToItem(window.contentItem, 0, 0);
        const spaceBelow = window.height - origin.y - root.height - root.popupGap - root.windowMargin;
        const spaceAbove = origin.y - root.popupGap - root.windowMargin;
        const opensUpward = spaceBelow < height && spaceAbove > spaceBelow;
        const available = Math.max(64, opensUpward ? spaceAbove : spaceBelow);
        const popupHeight = Math.min(height, available);
        popupPlacement.popupHeight = popupHeight;
        popupPlacement.opensUpward = opensUpward;
        popupPlacement.offsetY = opensUpward
            ? -(popupHeight + root.popupGap) : root.height + root.popupGap;
        const maxX = Math.max(0, window.width - root.windowMargin - root.width);
        const clampedX = Math.min(Math.max(origin.x, 0), maxX);
        popupPlacement.offsetX = clampedX - origin.x;
    }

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
        Accessible.ignored: true
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    Rectangle {
        id: trigger
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: DesktopTheme.scaled(32)
        radius: DesktopTheme.radius.md
        color: "transparent"
        border.width: 1
        border.color: DesktopKeys.showsFocus(root) || popup.opened ? DesktopTheme.color.ring : DesktopTheme.color.inputBoundary

        DesktopText {
            anchors.left: parent.left
            anchors.leftMargin: 10
            anchors.right: chevron.left
            anchors.rightMargin: 6
            anchors.verticalCenter: parent.verticalCenter
            text: root.currentLabel.length > 0 ? root.currentLabel : root.placeholderText
            Accessible.ignored: true
            typeRole: DesktopTheme.text.body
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
                root.toggle()
            }
        }
    }

    QtObject {
        id: popupPlacement
        property bool opensUpward: false
        property real offsetX: 0
        property real offsetY: root.height + root.popupGap
        property int popupHeight: root.preferredPopupHeight()
    }

    DesktopPopup {
        id: popup
        accessibleName: root.spokenName
        x: Math.round(popupPlacement.offsetX)
        y: Math.round(popupPlacement.offsetY)
        width: root.width
        height: popupPlacement.popupHeight
        padding: 4
        focus: true
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
        background: Item {
            RectangularShadow {
                anchors.fill: popupSurface
                radius: popupSurface.radius
                blur: 24
                offset: Qt.vector2d(0, 4)
                color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                               DesktopTheme.color.background.b, 0.45)
            }
            Rectangle {
                id: popupSurface
                anchors.fill: parent
                color: DesktopTheme.color.popover
                border.color: DesktopTheme.color.border
                border.width: 1
                radius: DesktopTheme.radius.xl
            }
        }
        contentItem: FocusScope {
            id: popupFocus
            focus: true
            implicitHeight: list.contentHeight
            ListView {
                id: list
                anchors.fill: parent
                focus: true
                keyNavigationEnabled: false
                Accessible.role: Accessible.List
                Accessible.name: root.spokenName
                clip: true
                spacing: 2
                model: root.options
                boundsBehavior: Flickable.StopAtBounds
                delegate: Rectangle {
                    id: option
                    readonly property bool chosen: index === root.currentIndex
                    width: list.width
                    height: root.optionHeight
                    radius: DesktopTheme.radius.sm
                    color: option.chosen ? DesktopTheme.color.selected
                        : (index === list.currentIndex || itemMouse.containsMouse ? DesktopTheme.color.hover : "transparent")
                    opacity: root.optionDisabled(modelData) ? 0.45 : 1.0
                    Accessible.role: Accessible.ListItem
                    Accessible.name: root.optionLabel(modelData)
                    Accessible.focusable: true
                    Accessible.selectable: true
                    Accessible.selected: option.chosen
                    Accessible.onPressAction: root.selectIndex(index)
                    DesktopFocusRing {
                        controlRadius: option.radius
                        inset: true
                    }
                    DesktopIcon {
                        id: chosenMark
                        objectName: "chosenMark"
                        visible: option.chosen
                        anchors.right: parent.right
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        name: "check"
                        size: 14
                        color: DesktopTheme.color.stateAccentText
                    }
                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 8
                        anchors.right: chosenMark.visible ? chosenMark.left : parent.right
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.optionLabel(modelData)
                        Accessible.ignored: true
                        typeRole: DesktopTheme.text.body
                        color: DesktopTheme.color.foreground
                    }
                    MouseArea {
                        id: itemMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onClicked: root.selectIndex(index)
                    }
                }
            }
            Keys.onPressed: function(event) {
                const row = DesktopKeys.rowFor(event, list.currentIndex, root.optionCount);
                if (row >= 0) {
                    list.currentIndex = row;
                    event.accepted = true;
                } else if (root.typeAhead(event)) {
                    event.accepted = true;
                } else if (DesktopKeys.presses(event)) {
                    root.selectIndex(list.currentIndex >= 0 ? list.currentIndex : 0);
                    event.accepted = true;
                } else if (event.key === Qt.Key_Escape) {
                    root.close();
                    event.accepted = true;
                }
            }
        }
        onAboutToShow: {
            root.updatePopupPlacement();
            list.currentIndex = root.currentIndex;
        }
        onOpened: {
            Qt.callLater(function() { list.forceActiveFocus() })
        }
        onClosed: {
            if (root.activeFocus) root.forceActiveFocus()
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Down || event.key === Qt.Key_Up
                || !(event.key === Qt.Key_Space && root.typed.length > 0) && DesktopKeys.presses(event)) {
            root.toggle()
            event.accepted = true
        } else if (root.typeAhead(event)) {
            event.accepted = true
        }
    }
}
