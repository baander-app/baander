import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Spans as bars on a time axis. With `branches`, a row that has children can be collapsed: Left and Right do that and
 * step between a parent and its first child. Up, Down, Home and End move the cursor, Return activates its row, and
 * Escape asks to close the inspector.
 */
Rectangle {
    id: root
    /** What `AdminSpanFormat.timeline()` or `trace()` returned. */
    property var timeline: ({ duration: 0, rows: [] })
    property bool branches: false
    property string selectedKey: ""
    property string emptyText: ""
    property int zoom: 1

    property var collapsed: ({})
    property string cursorKey: ""
    readonly property var visibleRows: {
        let hiddenBelow = Infinity
        return root.timeline.rows.filter(row => {
            if (row.depth > hiddenBelow) return false
            hiddenBelow = root.branches && root.collapsed[row.key] ? row.depth : Infinity
            return true
        })
    }
    readonly property bool allCollapsed: root.timeline.rows.every(row => row.childCount === 0 || root.collapsed[row.key] === true)
    readonly property alias list: list

    readonly property real nameWidth: Math.max(140, Math.min(320, root.width * 0.35))
    readonly property real durationWidth: DesktopTheme.scaled(90)
    readonly property real axisWidth: Math.max(60, root.width - root.nameWidth - root.durationWidth - 40)

    signal activated(var span)
    signal closeRequested()

    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    AdminSpanFormat { id: spanFormat }
    DesktopRowModel { id: rowModel; keyField: "key"; items: root.visibleRows }

    onCursorKeyChanged: list.currentIndex = root.indexOf(root.cursorKey)

    function indexOf(key) { return root.visibleRows.findIndex(row => row.key === key) }

    function moveTo(index) {
        if (index < 0 || index >= root.visibleRows.length) return
        root.cursorKey = root.visibleRows[index].key
        list.positionViewAtIndex(index, ListView.Contain)
    }

    function setCollapsed(key, on) {
        const next = Object.assign({}, root.collapsed)
        next[key] = on
        root.collapsed = next
        root.leaveHidden(key)
    }

    function setAllCollapsed(on) {
        const next = {}
        for (const row of root.timeline.rows) if (on && row.childCount > 0) next[row.key] = true
        root.collapsed = next
        root.leaveHidden(root.visibleRows.length > 0 ? root.visibleRows[0].key : "")
    }

    /** Nothing that a collapsed branch hides stays selected or under the cursor. */
    function leaveHidden(key) {
        if (root.cursorKey.length > 0 && root.indexOf(root.cursorKey) < 0) root.cursorKey = key
        if (root.selectedKey.length > 0 && root.indexOf(root.selectedKey) < 0) root.closeRequested()
    }

    component Cell: DesktopText {
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        elide: Text.ElideRight
    }

    Cell { x: 12; y: 8; width: root.nameWidth; text: "Service & Operation" }
    Cell {
        x: root.width - width - 12
        y: 8
        width: root.durationWidth
        text: "Duration"
        horizontalAlignment: Text.AlignRight
    }

    // The axis scrolls sideways, and the bars of every row follow it.
    Flickable {
        id: axis
        objectName: "spanAxis"
        x: 12 + root.nameWidth + 8
        width: root.axisWidth
        height: DesktopTheme.scaled(36)
        clip: true
        contentWidth: root.axisWidth * root.zoom
        boundsBehavior: Flickable.StopAtBounds
        ScrollBar.horizontal: ScrollBar { policy: root.zoom > 1 ? ScrollBar.AlwaysOn : ScrollBar.AlwaysOff }

        Repeater {
            model: 5
            delegate: Cell {
                readonly property real place: index / 4
                visible: index % 2 === 0 || axis.contentWidth >= 400
                y: 8
                x: Math.min(axis.contentWidth - implicitWidth, Math.max(0, axis.contentWidth * place - implicitWidth / 2))
                text: spanFormat.duration(root.timeline.duration * place)
            }
        }
    }

    Rectangle { id: line; y: axis.height; width: parent.width; height: 1; color: DesktopTheme.color.border }

    ListView {
        id: list
        objectName: "spansTimelineList"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: line.bottom
        anchors.bottom: parent.bottom
        anchors.margins: 2
        clip: true
        activeFocusOnTab: true
        keyNavigationEnabled: false
        boundsBehavior: Flickable.StopAtBounds
        highlightFollowsCurrentItem: false
        currentIndex: -1
        model: rowModel
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        Accessible.role: Accessible.Tree
        Accessible.name: "Spans"

        // The inspector takes its height from the list.
        onHeightChanged: {
            const selected = root.indexOf(root.selectedKey)
            if (selected >= 0) list.positionViewAtIndex(selected, ListView.Contain)
        }

        WheelHandler {
            orientation: Qt.Horizontal
            onWheel: event => axis.contentX = Math.max(0, Math.min(axis.contentWidth - axis.width,
                axis.contentX - (event.pixelDelta.x || event.angleDelta.x / 2)))
        }

        Keys.onPressed: event => {
            const index = root.indexOf(root.cursorKey)
            const row = root.visibleRows[index]
            const parent = row ? row.parentKey : ""
            const branch = root.branches && row !== undefined
            switch (event.key) {
            case Qt.Key_Down: root.moveTo(Math.min(root.visibleRows.length - 1, index + 1)); break
            case Qt.Key_Up: root.moveTo(Math.max(0, index - 1)); break
            case Qt.Key_Home: root.moveTo(0); break
            case Qt.Key_End: root.moveTo(root.visibleRows.length - 1); break
            case Qt.Key_Left:
                if (branch && row.childCount > 0 && !root.collapsed[row.key]) root.setCollapsed(row.key, true)
                else if (branch) root.moveTo(root.indexOf(parent))
                break
            case Qt.Key_Right:
                if (branch && root.collapsed[row.key]) root.setCollapsed(row.key, false)
                else if (branch && row.childCount > 0) root.moveTo(index + 1)
                break
            case Qt.Key_Return:
            case Qt.Key_Enter:
            case Qt.Key_Space:
                if (row) root.activated(row.span)
                break
            case Qt.Key_Escape:
                if (root.selectedKey.length === 0) return
                root.closeRequested()
                break
            default: return
            }
            event.accepted = true
        }

        delegate: Rectangle {
            id: rowItem
            objectName: "spanRow-" + row.span.span_id
            readonly property var row: JSON.parse(model.json)
            readonly property bool failed: row.span.isError
            readonly property bool selected: row.key === root.selectedKey
            readonly property color barColor: spanFormat.color(row.span)

            function choose() {
                list.forceActiveFocus()
                root.cursorKey = rowItem.row.key
                root.activated(rowItem.row.span)
            }

            width: list.width
            height: DesktopTheme.scaled(34)

            Accessible.role: Accessible.TreeItem
            Accessible.name: spanName.text + ", " + rowItem.row.span.durationText
            Accessible.focusable: true
            Accessible.selectable: true
            Accessible.selected: rowItem.selected
            Accessible.expandable: toggle.visible
            Accessible.expanded: toggle.visible && !root.collapsed[rowItem.row.key]
            Accessible.onPressAction: rowItem.choose()

            color: selected ? DesktopTheme.color.selected
                : (row.key === root.cursorKey && list.activeFocus ? DesktopTheme.color.hover : "transparent")

            Rectangle {
                anchors.bottom: parent.bottom
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
                opacity: 0.5
            }

            MouseArea {
                anchors.fill: parent
                cursorShape: Qt.PointingHandCursor
                onClicked: rowItem.choose()
            }

            Item {
                x: 10
                width: root.nameWidth
                height: parent.height

                DesktopIconButton {
                    id: toggle
                    objectName: "spanToggle-" + rowItem.row.span.span_id
                    x: Math.min(8, rowItem.row.depth) * 12
                    anchors.verticalCenter: parent.verticalCenter
                    visible: root.branches && rowItem.row.childCount > 0
                    activeFocusOnTab: false
                    size: "iconSm"
                    variant: "ghost"
                    iconName: root.collapsed[rowItem.row.key] ? "chevron-right" : "chevron-down"
                    tooltip: root.collapsed[rowItem.row.key] ? "Expand" : "Collapse"
                    onClicked: root.setCollapsed(rowItem.row.key, !root.collapsed[rowItem.row.key])
                }
                Rectangle {
                    id: mark
                    anchors.left: toggle.left
                    anchors.leftMargin: root.branches ? 32 : 2
                    anchors.verticalCenter: parent.verticalCenter
                    width: 8
                    height: 8
                    radius: 4
                    color: rowItem.barColor
                }
                DesktopText {
                    id: spanName
                    anchors.left: mark.right
                    anchors.leftMargin: 8
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    text: [rowItem.row.span.service + " · " + rowItem.row.span.operation_name, rowItem.row.span.errorLabel,
                        rowItem.row.missingParent ? "Missing parent" : ""].filter(part => part.length > 0).join(" · ")
                    typeRole: DesktopTheme.text.bodySm
                    color: rowItem.failed ? DesktopTheme.color.stateDestructive : DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
            }

            Item {
                x: axis.x - list.x
                width: axis.width
                height: parent.height
                clip: true

                Item {
                    x: -axis.contentX
                    width: axis.contentWidth
                    height: parent.height

                    Repeater {
                        model: 5
                        delegate: Rectangle {
                            x: Math.min(parent.width - 1, parent.width * index / 4)
                            width: 1
                            height: parent.height
                            color: DesktopTheme.color.border
                            opacity: 0.4
                        }
                    }
                    Rectangle {
                        x: Math.min(parent.width - width, parent.width * rowItem.row.offset)
                        anchors.verticalCenter: parent.verticalCenter
                        width: Math.max(3, parent.width * rowItem.row.length)
                        height: 12
                        radius: DesktopTheme.radius.sm
                        color: rowItem.barColor
                        border.width: rowItem.failed ? 2 : 0
                        border.color: DesktopTheme.color.destructive
                    }
                }
            }

            Cell {
                x: root.width - width - 14
                anchors.verticalCenter: parent.verticalCenter
                width: root.durationWidth
                horizontalAlignment: Text.AlignRight
                text: rowItem.row.span.durationText
                color: DesktopTheme.color.stateMutedForeground
                mono: true
            }
        }
    }

    DesktopText {
        anchors.centerIn: list
        visible: list.count === 0
        text: root.emptyText
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.mutedForeground
    }

    DesktopFocusRing { control: list; inset: true; controlRadius: root.radius }
}
