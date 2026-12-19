import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Column list used by the music column browser. */
FocusScope {
    id: root
    property string title: ""
    property var items: []
    property string selectedId: ""
    property bool loading: false
    property string errorMessage: ""
    property string emptyText: "Nothing here"

    readonly property alias listView: list

    signal itemSelected(string id)
    signal retryRequested()

    implicitWidth: 220
    implicitHeight: 220

    function selectIndex(index) {
        if (index < 0 || index >= items.length) return;
        const item = items[index];
        if (!item) return;
        root.itemSelected(String(item.id !== undefined ? item.id : item.label));
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border
        radius: DesktopTheme.radius.md
    }

    Column {
        anchors.fill: parent
        anchors.margins: 8
        spacing: 6

        Row {
            width: parent.width
            spacing: 6

            DesktopText {
                width: Math.max(0, parent.width - countLabel.width - 6)
                text: root.title
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            DesktopText {
                id: countLabel
                text: root.items ? String(root.items.length) : "0"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        Item {
            width: parent.width
            height: parent.height - 32

            DesktopSpinner {
                anchors.centerIn: parent
                visible: root.loading
                width: 20
                height: 20
            }

            Column {
                anchors.centerIn: parent
                visible: !root.loading && root.errorMessage.length > 0
                spacing: 6

                DesktopText {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: Math.min(implicitWidth, 180)
                    text: root.errorMessage
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                    horizontalAlignment: Text.AlignHCenter
                }

                DesktopButton {
                    anchors.horizontalCenter: parent.horizontalCenter
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.retryRequested()
                }
            }

            DesktopText {
                anchors.centerIn: parent
                visible: !root.loading && root.errorMessage.length === 0 && (!root.items || root.items.length === 0)
                text: root.emptyText
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            ListView {
                id: list
                anchors.fill: parent
                visible: !root.loading && root.errorMessage.length === 0
                clip: true
                spacing: 2
                model: root.items
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: FocusScope {
                    id: entry
                    readonly property string entryId: String(modelData.id !== undefined ? modelData.id : "")
                    readonly property bool selected: entryId.length > 0 && entryId === root.selectedId
                    width: list.width
                    height: modelData.sublabel ? 42 : 30
                    activeFocusOnTab: true

                    Rectangle {
                        anchors.fill: parent
                        radius: DesktopTheme.radius.sm
                        color: entry.selected ? DesktopTheme.color.highlight
                            : (entryMouse.containsMouse ? DesktopTheme.color.secondary : "transparent")
                        border.width: entry.activeFocus ? DesktopTheme.focus.ringWidth : 0
                        border.color: DesktopTheme.focus.ringColor
                    }

                    Column {
                        anchors.left: parent.left
                        anchors.leftMargin: 8
                        anchors.right: parent.right
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        spacing: 1

                        DesktopText {
                            width: parent.width
                            text: String(modelData.label || "")
                            typeRole: DesktopTheme.text.bodySm
                            font.weight: entry.selected ? 600 : 400
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            visible: modelData.sublabel !== undefined && String(modelData.sublabel).length > 0
                            width: parent.width
                            text: String(modelData.sublabel || "")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    MouseArea {
                        id: entryMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onClicked: {
                            entry.forceActiveFocus();
                            root.selectIndex(index);
                        }
                    }

                    Keys.onPressed: function(event) {
                        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
                            root.selectIndex(index);
                            event.accepted = true;
                        }
                    }
                }
            }
        }
    }
}
