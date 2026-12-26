import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

Rectangle {
    id: root
    property string text: ""
    property string tone: "error"
    visible: text.length > 0

    Accessible.role: Accessible.AlertMessage
    Accessible.name: root.text

    DesktopAnnouncement {
        item: root
        text: root.text
        urgent: root.tone === "error"
    }

    width: parent ? parent.width : 0
    height: visible ? alertText.implicitHeight + 20 : 0
    radius: DesktopTheme.radius.sm
    color: tone === "error"
        ? Qt.rgba(DesktopTheme.color.destructive.r, DesktopTheme.color.destructive.g,
                  DesktopTheme.color.destructive.b, 0.12)
        : tone === "success"
            ? Qt.rgba(DesktopTheme.color.success.r, DesktopTheme.color.success.g,
                      DesktopTheme.color.success.b, 0.12)
            : DesktopTheme.color.secondary
    border.width: 1
    border.color: tone === "error"
        ? Qt.rgba(DesktopTheme.color.destructive.r, DesktopTheme.color.destructive.g,
                  DesktopTheme.color.destructive.b, 0.35)
        : DesktopTheme.color.border

    DesktopText {
        id: alertText
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 10
        text: root.text
        Accessible.ignored: true
        typeRole: DesktopTheme.text.bodySm
        color: root.tone === "error" ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }
}
