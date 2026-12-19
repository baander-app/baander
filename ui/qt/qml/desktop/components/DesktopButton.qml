import QtQuick
import Baander.DesktopTheme

/**
 * Web-like button. Properties: `text`, `variant` (primary, secondary, ghost, outline,
 * destructive, link), `size` (sm, md, lg, iconSm, icon, iconXs, iconLg), `iconName`,
 * `iconOnly`, `checkable`/`checked`, `enabled`; signals `clicked()` and `activated()`.
 */
FocusScope {
    id: root
    property string text: ""
    property string variant: "secondary"
    property string size: "md"
    property string iconName: ""
    property bool iconOnly: false
    property bool checkable: false
    property bool checked: false
    property int alignment: Text.AlignHCenter
    property int horizontalPaddingOverride: -1
    property bool destructive: variant === "destructive"
    readonly property bool hovered: mouse.containsMouse
    readonly property bool pressed: mouse.pressed
    readonly property bool iconButton: iconOnly || size.indexOf("icon") === 0
    readonly property Item background: background
    readonly property Item label: labelText
    readonly property Item icon: iconItem
    readonly property Item mouseArea: mouse
    readonly property Item focusRing: focusRing

    readonly property int controlHeight: {
        if (size === "sm") return 28
        if (size === "lg") return 40
        if (size === "iconSm") return 28
        if (size === "iconXs") return 24
        if (size === "iconLg") return 40
        return 34
    }
    readonly property int horizontalPadding: horizontalPaddingOverride >= 0 ? horizontalPaddingOverride : (size === "sm" || iconButton ? 10 : (size === "lg" ? 18 : 14))
    readonly property QtObject typeRole: root.size === "sm" ? DesktopTheme.text.bodySm : DesktopTheme.text.body
    readonly property int labelWeight: root.variant === "primary" || root.variant === "destructive"
        ? DesktopTheme.font.weightSemiBold : DesktopTheme.font.weightMedium
    readonly property color foregroundColor: {
        if (!root.enabled) return DesktopTheme.color.mutedForeground
        if (variant === "primary") return DesktopTheme.color.primaryForeground
        if (variant === "destructive") return DesktopTheme.color.destructiveForeground
        if (variant === "link") return DesktopTheme.color.accentText
        if (variant === "ghost") return DesktopTheme.color.foreground
        return DesktopTheme.color.secondaryForeground
    }
    readonly property color fillColor: {
        if (variant === "primary") {
            if (root.pressed) return DesktopTheme.color.primaryPressed
            if (root.hovered) return DesktopTheme.color.primaryHover
            return DesktopTheme.color.primary
        }
        if (variant === "destructive") {
            if (root.pressed) return DesktopTheme.color.destructivePressed
            if (root.hovered) return DesktopTheme.color.destructiveHover
            return DesktopTheme.color.destructive
        }
        if (variant === "secondary") {
            if (root.pressed || root.checked || root.checked === true && root.checkable) return DesktopTheme.color.highlight
            if (root.hovered) return DesktopTheme.color.highlight
            return DesktopTheme.color.secondary
        }
        if (variant === "ghost" || variant === "link") {
            if (root.pressed) return DesktopTheme.color.highlight
            if (root.hovered) return DesktopTheme.color.highlight
            return "transparent"
        }
        if (root.pressed) return DesktopTheme.color.highlight
        if (root.hovered) return DesktopTheme.color.highlight
        return "transparent"
    }
    readonly property color borderColor: {
        if (variant === "outline") return DesktopTheme.color.border
        if (variant === "secondary") return DesktopTheme.color.border
        return "transparent"
    }

    implicitWidth: iconButton ? controlHeight : Math.max(48, contentRow.implicitWidth + 2 * horizontalPadding)
    implicitHeight: controlHeight
    width: implicitWidth
    height: implicitHeight
    opacity: enabled ? 1.0 : 0.55
    focus: false
    activeFocusOnTab: true

    signal clicked()
    signal activated()

    function activate() {
        if (!root.enabled) return
        if (root.checkable) root.checked = !root.checked
        root.clicked()
        root.activated()
    }

    function toggle() {
        if (!root.enabled) return
        root.checked = !root.checked
        root.clicked()
        root.activated()
    }

    Rectangle {
        id: background
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.fillColor
        border.width: root.variant === "outline" || root.variant === "secondary" ? 1 : 0
        border.color: root.borderColor
        Behavior on color { ColorAnimation { duration: DesktopTheme.duration.hover } }
    }

    Row {
        id: contentRow
        anchors.verticalCenter: parent.verticalCenter
        x: root.alignment === Text.AlignLeft ? root.horizontalPadding : Math.round((root.width - contentRow.width) / 2)
        spacing: root.text.length > 0 && root.iconName.length > 0 ? 6 : 0

        DesktopIcon {
            id: iconItem
            visible: root.iconName.length > 0
            name: root.iconName
            color: root.foregroundColor
            size: root.size === "lg" || root.size === "iconLg" ? 18 : (root.size === "sm" || root.size === "iconSm" || root.size === "iconXs" ? 13 : 15)
            anchors.verticalCenter: parent.verticalCenter
        }

        DesktopText {
            id: labelText
            visible: !root.iconOnly && root.text.length > 0
            text: root.text
            typeRole: root.typeRole
            fontWeight: root.labelWeight
            color: root.foregroundColor
            anchors.verticalCenter: parent.verticalCenter
        }
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: {
            root.forceActiveFocus()
            root.activate()
        }
    }

    Rectangle {
        id: focusRing
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 1000
        radius: DesktopTheme.radius.md + DesktopTheme.focus.ringOffset
        color: "transparent"
        border.color: DesktopTheme.focus.ringColor
        border.width: DesktopTheme.focus.ringWidth
        visible: root.activeFocus
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate()
            event.accepted = true
        }
    }
}
