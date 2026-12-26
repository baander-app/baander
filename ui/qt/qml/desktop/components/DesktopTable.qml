import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Simple table helper. `columns` is a list of header strings and `rows` a list of row
 * arrays. With `rowsOpen` a click or Return on a row emits `rowClicked(index)`. `shares` holds each column's share of the
 * width; without it the columns are equally wide. The table is one Tab stop with the arrow keys inside. Qt Quick gives
 * a screen reader no cells, so it is a list to the reader, and each row says the names of its columns.
 */
Item {
    id: root
    /** What the rows are, for a screen reader. */
    property string accessibleName: ""
    property var columns: []
    property var rows: []
    property var shares: []
    property real rowHeight: DesktopTheme.scaled(36)
    property string emptyText: "No rows"

    readonly property alias rowsView: rowsView
    /** The height that shows every row. */
    readonly property real fittedHeight: root.rows.length * root.rowHeight + DesktopTheme.scaled(40)
    property bool rowsOpen: false
    signal rowClicked(int index)

    function columnWidth(index) {
        if (root.shares.length !== root.columns.length) return root.width / Math.max(1, root.columns.length)
        return root.width * root.shares[index] / root.shares.reduce((sum, share) => sum + share, 0)
    }

    function cellText(row, column) {
        return row && row[column] !== undefined ? String(row[column]) : ""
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
                        Accessible.ignored: true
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
        highlightFollowsCurrentItem: false
        // Rows by their number keep the focus and the place in the list when the values are read again.
        model: root.rows.length
        Accessible.role: Accessible.List
        Accessible.name: root.accessibleName

        ArrowGroup {}
        FocusReveal { view: rowsView }

        delegate: Rectangle {
            id: row
            readonly property var rowData: root.rows[index]
            width: rowsView.width
            height: root.rowHeight
            color: rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent"
            activeFocusOnTab: true

            Accessible.role: Accessible.ListItem
            Accessible.name: root.columns.map((column, place) => [String(column), root.cellText(row.rowData, place)])
                .filter(cell => cell[1].length > 0).map(cell => cell.join(": ")).join(", ")
            Accessible.onPressAction: if (root.rowsOpen) root.rowClicked(index)

            Keys.onPressed: event => {
                if (root.rowsOpen && DesktopKeys.presses(event)) root.rowClicked(index)
            }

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
                            text: root.cellText(row.rowData, index)
                            Accessible.ignored: true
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
                cursorShape: root.rowsOpen ? Qt.PointingHandCursor : Qt.ArrowCursor
                onClicked: {
                    row.forceActiveFocus()
                    if (root.rowsOpen) root.rowClicked(index)
                }
            }

            DesktopFocusRing { inset: true }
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
