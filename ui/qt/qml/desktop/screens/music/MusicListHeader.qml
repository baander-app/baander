import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Column header of the song list. A click on a sortable column asks for its order, a drag moves the column, and a
 * drag on its right edge resizes it. Right-click opens a checklist of all columns. With the keyboard, Return, Enter
 * or Space sorts, Ctrl+Left and Ctrl+Right move the focused column, Shift+Left and Shift+Right resize it, and the Menu
 * key or Shift+F10 opens the checklist.
 */
Item {
    id: root
    /** The `MusicListColumns` that the rows below share. */
    required property var layout
    property string sortField: ""
    property string sortDirection: ""

    readonly property alias columnMenu: columnMenu
    readonly property alias menuCheckboxes: checkboxRepeater
    readonly property alias cells: cellRepeater

    signal sortRequested(string field)

    implicitHeight: DesktopTheme.scaled(32)
    height: implicitHeight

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

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: mouse => columnMenu.showAt(mouse.x, mouse.y)
    }

    Row {
        id: headerRow
        anchors.fill: parent
        anchors.leftMargin: 8
        anchors.rightMargin: 8

        Repeater {
            id: cellRepeater
            model: root.layout.shown

            delegate: FocusScope {
                id: cell
                required property var modelData
                required property int index
                readonly property string columnId: modelData.id
                readonly property bool sortable: String(modelData.sortField || "").length > 0
                readonly property bool active: cell.sortable && root.sortField === modelData.sortField
                /** The place among the columns where the dragged column would land. */
                readonly property int targetPlace: {
                    if (!cellMouse.dragging) return cell.index;
                    const center = cell.x + cellMouse.dragged + cell.width / 2;
                    let place = 0;
                    for (let i = 0; i < cellRepeater.count; ++i) {
                        const other = cellRepeater.itemAt(i);
                        if (other !== cell && other.x + other.width / 2 < center) ++place;
                    }
                    return place;
                }

                objectName: "musicListHeader-" + cell.columnId
                width: root.layout.fitted[cell.columnId] || 0
                height: headerRow.height
                activeFocusOnTab: true
                z: cellMouse.dragging ? 1 : 0

                Accessible.role: Accessible.ColumnHeader
                Accessible.name: String(modelData.label)
                Accessible.description: cell.active ? (root.sortDirection === "desc" ? "Sorted descending" : "Sorted ascending") : ""
                Accessible.onPressAction: if (cell.sortable) root.sortRequested(cell.modelData.sortField)

                Keys.onPressed: event => {
                    const step = event.key === Qt.Key_Left ? -1 : (event.key === Qt.Key_Right ? 1 : 0);
                    if (DesktopKeys.activates(event) && cell.sortable) root.sortRequested(cell.modelData.sortField);
                    else if (step !== 0 && event.modifiers & Qt.ControlModifier) root.moveAndFocus(cell.columnId, cell.index + step);
                    else if (step !== 0 && event.modifiers & Qt.ShiftModifier) {
                        root.layout.resize(cell.columnId, root.layout.fitted, step * 16);
                        root.layout.save();
                    } else if (DesktopKeys.opensMenu(event)) columnMenu.showAt(cell.x, root.height);
                    else return;
                    event.accepted = true;
                }

                Rectangle {
                    anchors.fill: parent
                    anchors.margins: 1
                    radius: DesktopTheme.radius.sm
                    color: cellMouse.dragging ? DesktopTheme.color.pressed
                        : (cellMouse.containsMouse && cell.sortable ? DesktopTheme.color.hover : "transparent")
                    border.width: cell.activeFocus ? DesktopTheme.focus.ringWidth : 0
                    border.color: DesktopTheme.focus.ringColor
                    transform: Translate { x: cellMouse.dragged }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.margins: 8
                        anchors.verticalCenter: parent.verticalCenter
                        text: cell.modelData.label
                            + (cell.active ? (root.sortDirection === "desc" ? " \u25BC" : " \u25B2") : "")
                        typeRole: DesktopTheme.text.label
                        color: cellMouse.dragging || cellMouse.containsMouse
                            ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }
                }

                MouseArea {
                    id: cellMouse
                    property real pressedAt: 0
                    property real dragged: 0
                    property bool dragging: false
                    anchors.fill: parent
                    hoverEnabled: true
                    preventStealing: true
                    cursorShape: cell.sortable ? Qt.PointingHandCursor : Qt.ArrowCursor
                    onPressed: mouse => { pressedAt = mouse.x; }
                    onPositionChanged: mouse => {
                        if (!pressed) return;
                        if (!dragging && Math.abs(mouse.x - pressedAt) < 8) return;
                        dragging = true;
                        dragged = Math.max(-cell.x, Math.min(mouse.x - pressedAt, headerRow.width - cell.x - cell.width));
                    }
                    onReleased: {
                        if (!dragging) {
                            if (cell.sortable) root.sortRequested(cell.modelData.sortField);
                            return;
                        }
                        const place = cell.targetPlace;
                        dragged = 0;
                        dragging = false;
                        // The new order rebuilds the cells, this one included.
                        Qt.callLater(root.layout.move, cell.columnId, place);
                    }
                    onCanceled: {
                        dragged = 0;
                        dragging = false;
                    }
                }

                Rectangle {
                    objectName: "musicListDropMark"
                    visible: cellMouse.dragging && cell.targetPlace !== cell.index
                    x: {
                        const other = visible ? cellRepeater.itemAt(cell.targetPlace) : null;
                        if (!other) return 0;
                        return other.x - cell.x + (cell.targetPlace > cell.index ? other.width : 0) - 1;
                    }
                    width: 2
                    height: parent.height
                    color: DesktopTheme.color.primary
                }

                MouseArea {
                    id: edge
                    property real pressedAt: 0
                    property var start: ({})
                    objectName: "musicListResize-" + cell.columnId
                    visible: cell.index < cellRepeater.count - 1
                    anchors.right: parent.right
                    width: 7
                    height: parent.height
                    hoverEnabled: true
                    preventStealing: true
                    cursorShape: Qt.SplitHCursor
                    onPressed: mouse => {
                        pressedAt = edge.mapToItem(headerRow, mouse.x, 0).x;
                        start = root.layout.fitted;
                    }
                    onPositionChanged: mouse => {
                        if (pressed) root.layout.resize(cell.columnId, start, edge.mapToItem(headerRow, mouse.x, 0).x - pressedAt);
                    }
                    onReleased: root.layout.save()

                    Rectangle {
                        anchors.right: parent.right
                        anchors.verticalCenter: parent.verticalCenter
                        width: edge.containsMouse || edge.pressed ? 2 : 1
                        height: 16
                        color: edge.containsMouse || edge.pressed ? DesktopTheme.color.primary : DesktopTheme.color.border
                    }
                }
            }
        }
    }

    function moveAndFocus(columnId, place) {
        root.layout.move(columnId, place);
        const index = root.layout.shown.findIndex(column => column.id === columnId);
        cellRepeater.itemAt(index).forceActiveFocus();
    }

    DesktopPopup {
        id: columnMenu
        accessibleName: "Columns"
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

        onOpened: checkboxRepeater.itemAt(0).forceActiveFocus(Qt.TabFocusReason)
        contentItem: Column {
            spacing: 2
            width: parent ? parent.width : 192

            Repeater {
                id: checkboxRepeater
                model: root.layout.all

                delegate: DesktopCheckBox {
                    required property var modelData
                    objectName: "musicListColumnToggle-" + modelData.id
                    width: parent ? parent.width : 192
                    height: DesktopTheme.scaled(30)
                    text: modelData.label
                    checked: root.layout.visibleIds.indexOf(modelData.id) >= 0
                    onToggled: root.layout.toggle(modelData.id)
                }
            }
        }
    }
}
