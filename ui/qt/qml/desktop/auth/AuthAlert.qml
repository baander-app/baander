import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

/** A message of a page. An error or a success lies on the card itself, because a tint takes contrast from its text. */
Rectangle {
    id: root
    property string text: ""
    /** error, success or notice. */
    property string tone: "error"
    /** What a screen reader speaks. A text that counts down sets one that stays the same, which is spoken once. */
    property string spokenText: root.text
    readonly property bool notice: root.tone === "notice"
    readonly property color toneColor: root.tone === "error" ? DesktopTheme.color.destructive : DesktopTheme.color.success
    visible: text.length > 0

    Accessible.role: Accessible.AlertMessage
    Accessible.name: root.text

    DesktopAnnouncement {
        item: root
        text: root.spokenText
        urgent: root.tone === "error"
    }

    width: parent ? parent.width : 0
    height: visible ? alertText.implicitHeight + 20 : 0
    radius: DesktopTheme.radius.sm
    color: root.notice ? DesktopTheme.color.secondary : DesktopTheme.color.card
    border.width: 1
    border.color: root.notice ? DesktopTheme.color.border : root.toneColor

    DesktopIcon {
        id: icon
        anchors.left: parent.left
        anchors.leftMargin: 10
        anchors.verticalCenter: parent.verticalCenter
        visible: !root.notice
        name: root.tone === "error" ? "error" : "check"
        size: 16
        color: root.toneColor
    }

    DesktopText {
        id: alertText
        anchors.left: root.notice ? parent.left : icon.right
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
