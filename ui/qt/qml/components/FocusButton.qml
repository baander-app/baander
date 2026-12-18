import QtQuick
import Baander.Theme

Focusable {
    id: root
    property string text: ""
    property string variant: "secondary"
    property int alignment: Text.AlignHCenter
    property int horizontalPadding: Theme.space.md
    readonly property color backgroundColor: {
        if (variant === "primary") return Theme.color.primary;
        if (variant === "destructive") return Theme.color.destructive;
        if (variant === "ghost") return "transparent";
        return Theme.color.secondary;
    }
    readonly property color foregroundColor: {
        if (variant === "primary") return Theme.color.primaryForeground;
        if (variant === "destructive") return Theme.color.destructiveForeground;
        if (variant === "ghost") return Theme.color.foreground;
        return Theme.color.secondaryForeground;
    }

    radius: Theme.radius.md
    implicitWidth: Math.max(Theme.space.xl3, label.implicitWidth + 2 * horizontalPadding)
    implicitHeight: Theme.row.listHeight
    width: implicitWidth
    height: implicitHeight

    Rectangle {
        anchors.fill: parent
        color: root.backgroundColor
        radius: Theme.radius.md
    }

    TypeText {
        id: label
        anchors.fill: parent
        anchors.leftMargin: root.horizontalPadding
        anchors.rightMargin: root.horizontalPadding
        text: root.text
        typeRole: Theme.text.body
        color: root.foregroundColor
        horizontalAlignment: root.alignment
        verticalAlignment: Text.AlignVCenter
        elide: Text.ElideRight
    }
}
