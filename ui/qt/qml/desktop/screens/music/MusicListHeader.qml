import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Column header for the music list view. Clicking a sortable column emits sortRequested(field);
 * right-clicking opens a checklist of all columns and emits columnToggled(id).
 */
Item {
    id: root
    property var columns: []
    property var visibleColumns: []
    property var columnOrder: []
    property var columnWidths: ({})
    property string sortField: ""
    property string sortDirection: ""

    readonly property alias columnMenu: columnMenu
    readonly property alias menuCheckboxes: checkboxRepeater

    signal sortRequested(string field)
    signal columnToggled(string columnId)

    implicitHeight: 32
    height: implicitHeight

    function orderedColumns() {
        const list = Array.isArray(root.columns) ? root.columns : [];
        const order = Array.isArray(root.columnOrder) && root.columnOrder.length > 0
            ? root.columnOrder : list.map(function(column) { return column.id; });
        const out = [];
        for (let i = 0; i < order.length; ++i) {
            if (root.visibleColumns.indexOf(order[i]) < 0) continue;
            for (let j = 0; j < list.length; ++j) {
                if (String(list[j].id) === String(order[i])) {
                    out.push(list[j]);
                    break;
                }
            }
        }
        return out;
    }

    function baseWidth(column) {
        const configured = root.columnWidths && root.columnWidths[column.id] !== undefined
            ? Number(root.columnWidths[column.id]) : 0;
        const width = configured > 0 ? configured : Number(column.width || 150);
        return Math.max(40, width);
    }

    readonly property var fittedWidths: {
        const columns = root.orderedColumns();
        const result = {};
        const bases = [];
        let total = 0;
        for (let i = 0; i < columns.length; ++i) {
            const width = root.baseWidth(columns[i]);
            bases.push(width);
            total += width;
        }
        const available = Math.max(0, root.width - 16);
        if (total <= available) {
            for (let i = 0; i < columns.length; ++i) result[String(columns[i].id)] = bases[i];
            return result;
        }
        const mins = [];
        const extras = [];
        let minimumTotal = 0;
        let flexTotal = 0;
        for (let i = 0; i < columns.length; ++i) {
            const minimum = String(columns[i].id) === "#" ? 40 : 68;
            mins.push(minimum);
            minimumTotal += minimum;
            const extra = Math.max(0, bases[i] - minimum);
            extras.push(extra);
            flexTotal += extra;
        }
        if (available <= minimumTotal) {
            for (let i = 0; i < columns.length; ++i) {
                result[String(columns[i].id)] = available * mins[i] / Math.max(1, minimumTotal);
            }
            return result;
        }
        const pool = available - minimumTotal;
        for (let i = 0; i < columns.length; ++i) {
            const fitted = flexTotal > 0 ? mins[i] + extras[i] * pool / flexTotal : mins[i];
            result[String(columns[i].id)] = fitted;
        }
        return result;
    }

    function widthFor(column) {
        const key = column && column.id !== undefined ? String(column.id) : "";
        if (root.fittedWidths[key] !== undefined) return root.fittedWidths[key];
        return Math.max(40, root.baseWidth(column));
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.secondary
        radius: DesktopTheme.radius.sm

        Rectangle {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.bottom: parent.bottom
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Row {
        id: headerRow
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8

        Repeater {
            model: root.orderedColumns()

            delegate: Item {
                readonly property var column: modelData || ({ id: "", label: "" })
                readonly property bool sortable: String(column.sortField || "").length > 0
                readonly property bool active: root.sortField === String(column.sortField || "")
                width: root.widthFor(column)
                height: headerRow.height

                Rectangle {
                    anchors.fill: parent
                    anchors.margins: 1
                    radius: DesktopTheme.radius.sm
                    color: headerMouse.containsMouse && parent.sortable
                        ? DesktopTheme.color.highlight : "transparent"
                }

                DesktopText {
                    anchors.left: parent.left
                    anchors.leftMargin: 8
                    anchors.right: parent.right
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: String(parent.column.label || "")
                        + (parent.active
                            ? (root.sortDirection === "desc" ? " \u25BC" : " \u25B2") : "")
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }

                MouseArea {
                    id: headerMouse
                    anchors.fill: parent
                    hoverEnabled: true
                    cursorShape: parent.sortable ? Qt.PointingHandCursor : Qt.ArrowCursor
                    onClicked: {
                        if (parent.sortable) root.sortRequested(String(parent.column.sortField))
                    }
                }
            }
        }
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        z: 100
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            root.columnMenu.showAt(mouse.x, mouse.y);
            mouse.accepted = true;
        }
    }

    Popup {
        id: columnMenu
        objectName: "musicListColumnMenu"
        width: 200
        padding: 4
        focus: true
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.sm
        }

        function showAt(parentX, parentY) {
            x = parentX;
            y = parentY;
            open();
        }

        contentItem: Column {
            spacing: 2
            width: parent ? parent.width : 192

            Repeater {
                id: checkboxRepeater
                model: root.columns

                delegate: DesktopCheckBox {
                    readonly property var column: modelData || ({ id: "", label: "" })
                    objectName: "musicListColumnToggle-" + String(column.id)
                    width: parent ? parent.width : 192
                    height: 30
                    text: String(column.label || "")
                    checked: root.visibleColumns.indexOf(String(column.id)) >= 0
                    onToggled: root.columnToggled(String(column.id))
                }
            }
        }
    }
}
