import QtQuick
import Baander.DesktopTheme

/** Centered empty-state message with an optional action button. */
FocusScope {
    id: root
    property string title: "Nothing here yet"
    property string description: ""
    property string iconName: ""
    property string actionText: ""
    /** For a surface on which muted text is too faint. */
    property color messageColor: DesktopTheme.color.mutedForeground

    readonly property alias titleText: titleLabel
    readonly property alias descriptionText: descriptionLabel
    readonly property alias actionButton: actionButton

    signal actionActivated()

    implicitWidth: 320
    implicitHeight: content.implicitHeight
    Accessible.role: Accessible.Grouping
    Accessible.name: root.title
    Accessible.description: root.description
    Accessible.focusable: true

    function focusInitial() {
        if (actionButton.visible) actionButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Column {
        id: content
        anchors.centerIn: parent
        width: Math.min(parent.width, 420)
        spacing: 10

        DesktopIcon {
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.iconName.length > 0
            name: root.iconName
            size: 30
            tone: "muted"
        }

        DesktopText {
            id: titleLabel
            width: parent.width
            text: root.title
            Accessible.ignored: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            id: descriptionLabel
            width: parent.width
            visible: root.description.length > 0
            text: root.description
            Accessible.ignored: true
            typeRole: DesktopTheme.text.bodySm
            color: root.messageColor
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: actionButton
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.actionText.length > 0
            text: root.actionText
            variant: "secondary"
            size: "sm"
            onClicked: root.actionActivated()
        }
    }

    DesktopFocusRing {}
}
