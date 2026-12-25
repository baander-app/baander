import QtQuick
import Baander.DesktopTheme

/** A clickable list row with optional leading icon and trailing text. */
FocusScope {
    id: root
    property string title: ""
    property string subtitle: ""
    /** A third line below the subtitle. */
    property string detail: ""
    property string iconName: ""
    property string trailingText: ""
    property bool selected: false
    property bool showSeparator: false

    readonly property color secondaryColor: root.selected || rowMouse.containsMouse
        ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
    readonly property alias titleText: titleLabel
    readonly property alias subtitleText: subtitleLabel

    signal clicked()
    signal activated()

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.title, root.subtitle, root.detail, root.trailingText].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: root.activate()

    implicitWidth: 240
    implicitHeight: DesktopTheme.scaled((subtitle.length > 0 ? 52 : 40) + (detail.length > 0 ? 18 : 0))
    activeFocusOnTab: true

    function activate() {
        if (!root.enabled) return
        root.clicked()
        root.activated()
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: root.selected ? DesktopTheme.color.selected
            : (rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent")
    }

    DesktopIcon {
        id: leadingIcon
        anchors.left: parent.left
        anchors.leftMargin: 10
        anchors.verticalCenter: parent.verticalCenter
        visible: root.iconName.length > 0
        name: root.iconName
        size: 15
        color: root.selected ? DesktopTheme.color.stateAccentText : root.secondaryColor
    }

    Column {
        anchors.left: leadingIcon.visible ? leadingIcon.right : parent.left
        anchors.leftMargin: leadingIcon.visible ? 10 : 12
        anchors.right: trailing.left
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        spacing: 2

        DesktopText {
            id: titleLabel
            width: parent.width
            text: root.title
            Accessible.ignored: true
            typeRole: DesktopTheme.text.bodySm
            fontWeight: root.selected ? DesktopTheme.font.weightSemiBold : DesktopTheme.font.weightRegular
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
        }

        DesktopText {
            id: subtitleLabel
            width: parent.width
            visible: root.subtitle.length > 0
            text: root.subtitle
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: root.secondaryColor
            elide: Text.ElideRight
        }

        DesktopText {
            width: parent.width
            visible: root.detail.length > 0
            text: root.detail
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: root.secondaryColor
            elide: Text.ElideRight
        }
    }

    DesktopText {
        id: trailing
        anchors.right: parent.right
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter
        visible: root.trailingText.length > 0
        width: Math.min(implicitWidth, Math.max(0, root.width * 0.45))
        text: root.trailingText
        Accessible.ignored: true
        typeRole: DesktopTheme.text.caption
        color: root.secondaryColor
        elide: Text.ElideRight
    }

    Rectangle {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: 1
        visible: root.showSeparator
        color: DesktopTheme.color.border
    }

    MouseArea {
        id: rowMouse
        anchors.fill: parent
        hoverEnabled: true
        enabled: root.enabled
        cursorShape: Qt.PointingHandCursor
        onClicked: {
            root.forceActiveFocus()
            root.activate()
        }
    }

    DesktopFocusRing {}

    Keys.onPressed: function(event) {
        if (!DesktopKeys.activates(event)) return
        root.activate()
        event.accepted = true
    }
}
