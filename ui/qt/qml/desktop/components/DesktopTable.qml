import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Simple table helper. `columns` is a list of header strings and `rows` a list of row
 * arrays; clicking a row emits `rowClicked(index)`. `shares` holds each column's share of the
 * width; without it the columns are equally wide.
 */
Item {
    id: root
    property var columns: []
    property var rows: []
    property var shares: []
    property real rowHeight: DesktopTheme.scaled(36)
    property string emptyText: "No rows"

    readonly property alias rowsView: rowsView
    /** The height that shows every row. */
    readonly property real fittedHeight: root.rows.length * root.rowHeight + DesktopTheme.scaled(40)
    signal rowClicked(int index)

    function columnWidth(index) {
        if (root.shares.length !== root.columns.length) return root.width / Math.max(1, root.columns.length)
        return root.width * root.shares[index] / root.shares.reduce((sum, share) => sum + share, 0)
    }

    implicitWidth: 400
    implicitHeight: 200

    Rectangle {
        id: header
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: DesktopTheme.scaled(34)
        color: DesktopTheme.color.secondary
        radius: DesktopTheme.radius.md

        Row {
            anchors.fill: parent
            Repeater {
                model: root.columns
                delegate: Item {
                    width: root.columnWidth(index)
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
            color: rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent"

            Row {
                anchors.fill: parent
                Repeater {
                    model: root.columns
                    delegate: Item {
                        width: root.columnWidth(index)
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
                cursorShape: Qt.PointingHandCursor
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
