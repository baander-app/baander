import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    property string primaryActionText: "Play"
    property bool showSecondaryAction: true
    property string secondaryActionText: "Shuffle"
    property bool showBack: true
    property color accentColor: Theme.color.accentText
    property color artworkColor: Theme.color.muted
    readonly property int headerHeight: Theme.row.listHeight

    property alias backButton: backButton
    property alias primaryButton: primaryButton
    property alias secondaryButton: secondaryButton
    property alias accentUnderline: accentLine
    property alias titleText: titleLabel
    property alias subtitleText: subtitleLabel

    signal backRequested()
    signal primaryActionTriggered()
    signal secondaryActionTriggered()

    implicitHeight: headerHeight
    height: headerHeight
    width: parent ? parent.width : 0

    function focusInitial() {
        if (primaryButton.visible) primaryButton.forceActiveFocus();
        else if (backButton.visible) backButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Rectangle {
        id: thumbnail
        x: 0
        y: (root.height - Theme.space.xl) / 2
        width: Theme.space.xl
        height: Theme.space.xl
        radius: Theme.radius.sm
        color: root.artworkColor
    }

    Row {
        id: buttonsRow
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        spacing: Theme.space.sm

        FocusButton {
            id: backButton
            visible: root.showBack
            text: "Back"
            variant: "ghost"
            onActivated: root.backRequested()
        }

        FocusButton {
            id: secondaryButton
            visible: root.showSecondaryAction
            text: root.secondaryActionText
            variant: "secondary"
            onActivated: root.secondaryActionTriggered()
        }

        FocusButton {
            id: primaryButton
            text: root.primaryActionText
            variant: "primary"
            onActivated: root.primaryActionTriggered()
        }
    }

    Column {
        id: titleColumn
        x: thumbnail.x + thumbnail.width + Theme.space.sm
        y: (root.height - titleColumn.height) / 2
        width: Math.max(0, buttonsRow.x - titleColumn.x - Theme.space.sm)
        spacing: 0

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }

        TypeText {
            id: subtitleLabel
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignLeft
            elide: Text.ElideRight
        }
    }

    Rectangle {
        id: accentLine
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: Theme.focus.ringWidth
        color: root.accentColor
    }
}
