import QtQuick
import Baander.Theme

/** A button of the TV mode. One that shows only its icon still has its `text`, which a screen reader reads. */
Focusable {
    id: root
    property string text: ""
    /** A key of LucideIcons, shown before the text. */
    property string icon: ""
    property bool iconOnly: false
    /** What the button switches is on. */
    property bool checked: false
    property string variant: "secondary"
    property int alignment: Text.AlignHCenter
    property int horizontalPadding: Theme.space.md
    /** `link` leads elsewhere and has no surface, like `ghost`. */
    readonly property bool bare: root.variant === "ghost" || root.variant === "link"
    readonly property color backgroundColor: {
        if (variant === "primary") return Theme.color.primary;
        if (variant === "destructive") return Theme.color.destructive;
        if (root.bare) return "transparent";
        return Theme.color.secondary;
    }
    readonly property color foregroundColor: {
        if (variant === "primary") return Theme.color.primaryForeground;
        if (variant === "destructive") return Theme.color.destructiveForeground;
        if (variant === "ghost") return Theme.color.foreground;
        if (variant === "link") return Theme.color.accentText;
        return Theme.color.secondaryForeground;
    }

    Accessible.role: Accessible.Button
    Accessible.name: root.text
    Accessible.checked: root.checked
    Accessible.onPressAction: root.activated()

    // Only a tile grows with the focus.
    grows: false
    radius: Theme.radius.md
    implicitWidth: Math.max(Theme.space.xl3, content.implicitWidth + 2 * horizontalPadding)
    implicitHeight: Theme.row.listHeight
    width: implicitWidth
    height: implicitHeight

    Rectangle {
        anchors.fill: parent
        color: root.backgroundColor
        radius: Theme.radius.md
    }

    Item {
        id: content
        readonly property int iconRoom: sign.visible ? sign.width + (label.visible ? Theme.space.xs : 0) : 0
        anchors.fill: parent
        anchors.leftMargin: root.horizontalPadding
        anchors.rightMargin: root.horizontalPadding
        implicitWidth: content.iconRoom + (label.visible ? label.implicitWidth : 0)

        Icon {
            id: sign
            visible: root.icon.length > 0
            name: root.icon
            size: 36
            color: label.color
            filled: root.icon === "play" || root.icon === "pause"
            anchors.verticalCenter: parent.verticalCenter
            x: root.alignment === Text.AlignLeft ? 0 : Math.max(0, Math.round((content.width - content.implicitWidth) / 2))
        }

        TypeText {
            id: label
            visible: !root.iconOnly
            x: root.alignment === Text.AlignLeft || sign.visible ? sign.x + content.iconRoom : 0
            width: Math.max(0, content.width - x)
            height: content.height
            text: root.text
            typeRole: Theme.text.body
            fontWeight: root.variant === "link" ? Theme.font.weightRegular : Theme.font.weightSemiBold
            color: root.foregroundColor
            horizontalAlignment: sign.visible ? Text.AlignLeft : root.alignment
            verticalAlignment: Text.AlignVCenter
            elide: Text.ElideRight
        }
    }
}
