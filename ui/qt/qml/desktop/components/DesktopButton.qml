import QtQuick
import Baander.DesktopTheme

/**
 * Web-like button. Properties: `text`, `variant` (primary, secondary, ghost, outline,
 * destructive, link), `size` (sm, md, lg, iconSm, icon, iconXs, iconLg), `iconName`,
 * `iconOnly`, `checkable`/`checked`, `enabled`; signals `clicked()` and `activated()`. `text` names an icon-only button too.
 * `checked` marks a control that is on, chosen or open: the selected fill and an accent icon. The fill alone is faint,
 * and the neutral accent has no hue, so an icon-only button also gets a dot and, where `marked`, a labelled one a short
 * line. `twoState` announces the state while it is off as well, so a button that binds `checked` sets it.
 */
FocusScope {
    id: root
    property string text: ""
    property string variant: "secondary"
    property string size: "md"
    property string iconName: ""
    /** The colour of a disc in the place of the icon, such as a sample of paper, or null. */
    property var swatch: null
    property bool iconOnly: false
    property bool checkable: false
    property bool checked: false
    property bool twoState: root.checkable
    property bool marked: root.twoState && root.alignment !== Text.AlignLeft
    property int alignment: Text.AlignHCenter
    property int horizontalPaddingOverride: -1
    property QtObject typeRoleOverride: null
    property int fontWeightOverride: -1
    property var foregroundOverride: null
    property bool rightClickEnabled: false
    /** It lies on a page of an issue or a book. */
    property bool onPaper: false
    property bool destructive: variant === "destructive"
    readonly property bool hovered: mouse.containsMouse
    readonly property bool pressed: mouse.pressed
    readonly property bool iconButton: iconOnly || size.indexOf("icon") === 0
    readonly property bool filled: variant === "primary" || variant === "destructive"
    readonly property bool on: root.checked && !root.filled
    readonly property Item background: background
    readonly property Item label: labelText
    readonly property Item icon: iconItem
    readonly property Item mouseArea: mouse
    readonly property Item focusRing: focusRing
    readonly property Item onMark: onMark

    readonly property int controlHeight: {
        if (size === "iconLg") return 40
        if (size === "icon") return 32
        if (size === "iconSm") return 28
        if (size === "iconXs") return 24
        if (size === "sm") return DesktopTheme.scaled(28)
        if (size === "lg") return DesktopTheme.scaled(36)
        return DesktopTheme.scaled(32)
    }
    readonly property int horizontalPadding: horizontalPaddingOverride >= 0 ? horizontalPaddingOverride
        : (iconButton ? Math.max(0, (controlHeight - iconSize) / 2) : 10)
    readonly property QtObject typeRole: root.typeRoleOverride !== null && root.typeRoleOverride !== undefined
        ? root.typeRoleOverride
        : (root.size === "sm" ? DesktopTheme.text.bodySm : DesktopTheme.text.body)
    readonly property int labelWeight: root.fontWeightOverride >= 0
        ? root.fontWeightOverride
        : (root.variant === "primary" || root.variant === "destructive"
            ? DesktopTheme.font.weightSemiBold : DesktopTheme.font.weightMedium)
    readonly property color foregroundColor: {
        if (root.foregroundOverride !== null && root.foregroundOverride !== undefined) return root.foregroundOverride
        if (!root.enabled) return root.on
            ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
        if (variant === "primary") return DesktopTheme.color.primaryForeground
        if (variant === "destructive") return DesktopTheme.color.destructiveForeground
        if (variant === "link") return root.hovered || root.pressed || root.on
            ? DesktopTheme.color.stateAccentText : DesktopTheme.color.accentText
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
        if (root.pressed) return DesktopTheme.color.pressed
        if (root.on) return DesktopTheme.color.selected
        if (root.hovered) return DesktopTheme.color.hover
        return variant === "secondary" ? DesktopTheme.color.secondary : "transparent"
    }
    readonly property color iconColor: root.on && root.enabled && (root.foregroundOverride ?? null) === null
        ? DesktopTheme.color.stateAccentText : root.foregroundColor
    readonly property color borderColor: {
        if (variant === "outline") return DesktopTheme.color.inputBoundary
        return "transparent"
    }

    readonly property int iconSize: root.size === "iconLg" ? 18
        : (root.size === "iconXs" ? 12 : (root.size === "sm" ? 14 : 16))
    readonly property Item lead: swatchItem.visible ? swatchItem : iconItem
    readonly property real iconGap: root.text.length > 0 && root.lead.visible
        ? (root.size === "sm" ? 4 : 6) : 0
    readonly property real contentWidth: (root.lead.visible ? root.lead.width : 0)
        + (root.lead.visible && labelText.visible ? iconGap : 0)
        + (labelText.visible ? labelText.implicitWidth : 0)
    implicitWidth: iconButton ? controlHeight : Math.max(48, root.contentWidth + 2 * horizontalPadding)
    implicitHeight: Math.max(controlHeight, contentRow.height)
    width: implicitWidth
    height: implicitHeight
    opacity: enabled ? 1.0 : 0.5
    focus: false
    activeFocusOnTab: true

    signal clicked()
    signal activated()
    signal contextMenuRequested(real x, real y)

    Accessible.role: Accessible.Button
    Accessible.name: root.text
    Accessible.checkable: root.twoState
    Accessible.checked: root.twoState && root.checked
    Accessible.onPressAction: root.activate()
    Accessible.onToggleAction: root.activate()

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
        border.width: root.variant === "outline" ? 1 : 0
        border.color: root.borderColor
        Behavior on color { ColorAnimation { duration: DesktopTheme.duration.hover } }
    }

    Item {
        id: contentRow
        x: root.horizontalPadding
        width: Math.max(0, root.width - 2 * root.horizontalPadding)
        height: Math.max(root.lead.visible ? root.lead.height : 0,
                         labelText.visible ? labelText.implicitHeight : 0)
        anchors.verticalCenter: parent.verticalCenter

        readonly property real groupWidth: Math.min(root.contentWidth, width)
        readonly property real groupStart: root.alignment === Text.AlignLeft && !root.iconOnly
            ? 0 : Math.round((width - groupWidth) / 2)

        DesktopIcon {
            id: iconItem
            x: contentRow.groupStart
            visible: root.iconName.length > 0
            name: root.iconName
            color: root.iconColor
            size: root.iconSize
            anchors.verticalCenter: parent.verticalCenter
        }

        Rectangle {
            id: swatchItem
            x: contentRow.groupStart
            visible: (root.swatch ?? null) !== null
            width: 16
            height: 16
            radius: 8
            anchors.verticalCenter: parent.verticalCenter
            color: root.swatch ?? "transparent"
            border.width: 1
            border.color: DesktopTheme.color.inputBoundary
        }

        DesktopText {
            id: labelText
            x: contentRow.groupStart
                + (root.lead.visible ? root.lead.width + root.iconGap : 0)
            width: Math.min(implicitWidth, Math.max(0,
                contentRow.groupWidth - (root.lead.visible ? root.lead.width + root.iconGap : 0)))
            visible: !root.iconOnly && root.text.length > 0
            text: root.text
            Accessible.ignored: true
            typeRole: root.typeRole
            fontWeight: root.labelWeight
            color: root.foregroundColor
            anchors.verticalCenter: parent.verticalCenter
            elide: Text.ElideRight
        }
    }

    Rectangle {
        id: onMark
        objectName: "onMark"
        visible: root.on && (root.iconButton || root.marked)
        anchors.horizontalCenter: parent.horizontalCenter
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 1
        width: root.iconButton ? 3 : 16
        height: root.iconButton ? 3 : 2
        radius: height / 2
        color: root.iconColor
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

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        enabled: root.rightClickEnabled
        // It lies over the other area, whose hand its own arrow would hide.
        cursorShape: mouse.cursorShape
        z: 1001
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            root.contextMenuRequested(mouse.x, mouse.y);
            mouse.accepted = true;
        }
    }

    DesktopFocusRing {
        id: focusRing
        onPaper: root.onPaper
    }

    // A button that hides while it has focus, such as Retry, still receives the keys.
    Keys.enabled: root.visible
    Keys.onPressed: function(event) {
        if (DesktopKeys.presses(event)) root.activate()
        else if (root.rightClickEnabled && DesktopKeys.opensMenu(event)) root.contextMenuRequested(0, root.height)
        else return
        event.accepted = true
    }
}
