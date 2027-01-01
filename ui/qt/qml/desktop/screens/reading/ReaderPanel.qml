import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Stands at the right of the open issue or book, or over it in a narrow reader: the tabs, the button that closes it, and the
 * part of the open tab. The keys that move and turn the pages rest while the focus is in it.
 */
FocusScope {
    id: root
    /** `{ key, label }` of each tab. */
    property var entries: []
    /** The key of the open one. */
    property string tab: ""
    /** Its content, which has `takeFocus()`. */
    property Component part: null
    /** Whether it lies over the pages instead of beside them. */
    property bool covers: false

    readonly property alias tabs: tabs
    readonly property alias closeButton: closeButton
    /** The content of the open tab. */
    readonly property alias content: content.item

    signal tabChosen(string tab)
    signal closeRequested()

    Accessible.role: Accessible.Pane
    Accessible.name: {
        const words = root.entries.map((entry, index) => index === 0 ? entry.label : entry.label.toLowerCase());
        return words.length > 1 ? words.slice(0, -1).join(", ") + " and " + words[words.length - 1] : words.join("");
    }

    /** Gives the keys to the open tab. */
    function takeFocus() {
        content.focus = true;
        content.item.takeFocus();
    }

    onTabChanged: tabs.currentKey = root.tab

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.card

        // The pages below take no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    Item {
        id: head
        width: parent.width
        height: Math.max(48, DesktopTheme.scaled(32) + 16, tabs.height + 16)

        DesktopTabs {
            id: tabs
            anchors.left: parent.left
            anchors.leftMargin: 16
            anchors.right: closeButton.left
            anchors.rightMargin: 8
            anchors.verticalCenter: parent.verticalCenter
            Accessible.name: "What the panel shows"
            model: root.entries
            Component.onCompleted: tabs.currentKey = root.tab
            onTabSelected: key => root.tabChosen(key)
        }

        DesktopIconButton {
            id: closeButton
            objectName: "readerPanelClose"
            anchors.right: parent.right
            anchors.rightMargin: root.covers ? 8 : 16
            anchors.verticalCenter: parent.verticalCenter
            iconName: "close"
            tooltip: "Close the panel"
            variant: "ghost"
            onClicked: root.closeRequested()
        }

        Rectangle {
            anchors.bottom: parent.bottom
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Loader {
        id: content
        anchors.top: head.bottom
        anchors.bottom: parent.bottom
        width: parent.width
        sourceComponent: root.part
    }

    Rectangle {
        visible: !root.covers
        width: 1
        height: parent.height
        color: DesktopTheme.color.border
    }
}
