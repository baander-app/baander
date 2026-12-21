import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One song row in the music list view, rendering the currently visible columns. */
FocusScope {
    id: root
    property var song: ({})
    property int songIndex: 0
    property var columns: []
    property var visibleColumns: []
    property var columnOrder: []
    property var columnWidths: ({})
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    readonly property var orderedColumns: {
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
    readonly property alias contextMenu: itemContextMenu
    readonly property alias rowMouse: rowMouseArea

    signal activated()

    implicitHeight: 40
    activeFocusOnTab: true

    function baseWidth(column) {
        const configured = root.columnWidths && root.columnWidths[column.id] !== undefined
            ? Number(root.columnWidths[column.id]) : 0;
        const width = configured > 0 ? configured : Number(column.width || 150);
        return Math.max(40, width);
    }

    readonly property var fittedWidths: {
        const columns = root.orderedColumns;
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

    function formatDuration(seconds) {
        const value = Number(seconds);
        if (!isFinite(value) || value <= 0) return "\u2014";
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = function(number) { return number < 10 ? "0" + number : String(number); };
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function formatDate(text) {
        if (!text) return "";
        const date = new Date(String(text));
        if (isNaN(date.getTime())) return String(text);
        return date.toLocaleDateString();
    }

    function cellText(columnId) {
        const item = root.song || ({});
        if (columnId === "#") return String(root.songIndex + 1);
        if (columnId === "title") {
            return String(item.title || "Unknown") + (item.available === false ? " \u00B7 Unavailable" : "");
        }
        if (columnId === "artist") return String(item.artistName || "");
        if (columnId === "album") return String(item.albumName || "");
        if (columnId === "year") return item.year !== undefined && item.year !== null ? String(item.year) : "";
        if (columnId === "genre") return String(item.genre || "");
        if (columnId === "duration") {
            return root.formatDuration(item.length !== undefined ? item.length : item.duration);
        }
        if (columnId === "bitrate") {
            const bitrate = Number(item.bitrate);
            return isFinite(bitrate) && bitrate > 0 ? Math.round(bitrate / 1000) + " kbps" : "";
        }
        if (columnId === "format") return String(item.format || "");
        if (columnId === "createdAt") return root.formatDate(item.createdAt);
        return "";
    }

    function activate() {
        if (!root.enabled) return;
        root.forceActiveFocus();
        root.activated();
    }

    Rectangle {
        anchors.fill: parent
        color: rowMouseArea.containsMouse ? DesktopTheme.color.highlight : "transparent"
        border.width: root.activeFocus ? DesktopTheme.focus.ringWidth : 0
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.sm

        Row {
            anchors.fill: parent
            anchors.leftMargin: 8
            anchors.rightMargin: 8

            Repeater {
                model: root.orderedColumns

                delegate: Item {
                    readonly property var column: modelData || ({ id: "" })
                    readonly property string columnId: String(column.id || "")
                    readonly property bool muted: columnId === "#" || columnId === "year"
                        || columnId === "duration" || columnId === "createdAt"
                    width: root.widthFor(column)
                    height: parent.height

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 8
                        anchors.right: parent.right
                        anchors.rightMargin: 8
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.cellText(parent.columnId)
                        typeRole: parent.columnId === "title"
                            ? DesktopTheme.text.bodySm : DesktopTheme.text.bodySm
                        fontWeight: parent.columnId === "title" ? 500 : 400
                        color: parent.columnId === "title" && root.song && root.song.available === false
                            ? DesktopTheme.color.mutedForeground
                            : (parent.muted ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground)
                        elide: Text.ElideRight
                    }
                }
            }
        }
    }

    MouseArea {
        id: rowMouseArea
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: root.activate()
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        z: 200
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            itemContextMenu.openFor(mouse.x, mouse.y, "song", root.song || ({}));
            mouse.accepted = true;
        }
    }

    DesktopItemContextMenu {
        id: itemContextMenu
        objectName: "musicListRowContextMenu"
        contextItem: root.song || ({})
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            root.activate();
            event.accepted = true;
        }
    }
}
