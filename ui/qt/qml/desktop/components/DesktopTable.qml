import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Simple table helper. `columns` is a list of header strings and `rows` a list of row
 * arrays; clicking a row emits `rowClicked(index)`.
 */
Item {
    id: root
    property var columns: []
    property var rows: []
    property real rowHeight: 36
    property string emptyText: "No rows"

    readonly property alias rowsView: rowsView
    signal rowClicked(int index)

    implicitWidth: 400
    implicitHeight: 200

    Rectangle {
        id: header
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: 34
        color: DesktopTheme.color.secondary
        radius: DesktopTheme.radius.md

        Row {
            anchors.fill: parent
            Repeater {
                model: root.columns
                delegate: Item {
                    width: root.width / Math.max(1, root.columns.length)
                    height: parent.height
                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 10
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: String(modelData)
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }
        }
    }

    ListView {
        id: rowsView
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: header.bottom
        anchors.bottom: parent.bottom
        clip: true
        model: root.rows
        delegate: Rectangle {
            readonly property var rowData: modelData
            width: rowsView.width
            height: root.rowHeight
            color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"

            Row {
                anchors.fill: parent
                Repeater {
                    model: root.columns
                    delegate: Item {
                        width: rowsView.width / Math.max(1, root.columns.length)
                        height: parent.height
                        DesktopText {
                            anchors.left: parent.left
                            anchors.leftMargin: 10
                            anchors.right: parent.right
                            anchors.rightMargin: 10
                            anchors.verticalCenter: parent.verticalCenter
                            text: rowData && rowData[index] !== undefined ? String(rowData[index]) : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                    }
                }
            }

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.bottom: parent.bottom
                height: 1
                color: DesktopTheme.color.border
            }

            MouseArea {
                id: rowMouse
                anchors.fill: parent
                hoverEnabled: true
                onClicked: root.rowClicked(index)
            }
        }

        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
    }

    DesktopEmptyState {
        anchors.centerIn: parent
        visible: rowsView.count === 0
        title: root.emptyText
        description: ""
    }
}
