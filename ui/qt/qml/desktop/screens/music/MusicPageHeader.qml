import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Page heading shared by the music screens: optional back button, title, subtitle and a
 * right-aligned action row supplied as children. A right click on it asks for the menu of the page's item.
 */
Item {
    id: root
    property string title: ""
    property string subtitle: ""
    property bool backVisible: false
    default property alias actions: actionRow.data

    signal backRequested()
    signal menuRequested(real x, real y)

    readonly property alias titleRow: titleRow
    readonly property alias actionRow: actionRow
    readonly property alias titleText: titleText
    readonly property alias actionRowWidth: actionRow.width
    readonly property real actionsNaturalWidth: {
        let total = 0
        let count = 0
        for (let i = 0; i < actionRow.children.length; ++i) {
            const child = actionRow.children[i]
            if (!child || child.visible === false) continue
            const childWidth = child.width > 0 ? child.width : child.implicitWidth
            total += childWidth + (count > 0 ? actionRow.spacing : 0)
            count += 1
        }
        return total
    }
    readonly property bool actionsInline: root.width >= 220 + root.actionsNaturalWidth + 16

    implicitHeight: root.actionsInline
        ? Math.max(44, Math.max(titleColumn.implicitHeight, actionRow.implicitHeight))
        : titleColumn.implicitHeight + 10 + actionRow.implicitHeight

    Keys.onPressed: event => {
        if (!DesktopKeys.opensMenu(event)) return;
        root.menuRequested(0, root.height);
        event.accepted = true;
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: mouse => root.menuRequested(mouse.x, mouse.y)
    }

    Row {
        id: titleRow
        x: 0
        y: root.actionsInline ? Math.max(0, (root.height - height) / 2) : 0
        width: root.actionsInline
            ? Math.max(0, root.width - actionRow.width - 12)
            : root.width
        spacing: 10

        DesktopIconButton {
            id: backButton
            objectName: "musicBackButton"
            visible: root.backVisible
            iconName: "chevron-left"
            tooltip: "Back"
            size: "iconSm"
            variant: "ghost"
            onClicked: root.backRequested()
        }

        Column {
            id: titleColumn
            width: Math.max(0, titleRow.width - (backButton.visible ? backButton.width + titleRow.spacing : 0))
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                id: titleText
                width: parent.width
                Accessible.role: Accessible.Heading
                text: root.title
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopText {
                width: parent.width
                visible: root.subtitle.length > 0
                text: root.subtitle
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }

    Flow {
        id: actionRow
        x: root.actionsInline ? Math.max(0, root.width - width) : 0
        y: root.actionsInline ? Math.max(0, (root.height - height) / 2)
            : titleRow.y + titleRow.height + 10
        width: root.actionsInline ? root.actionsNaturalWidth : root.width
        spacing: 8
    }
}
