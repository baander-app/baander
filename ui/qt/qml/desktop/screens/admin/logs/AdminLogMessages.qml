import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The list of log messages. Up, Down, Home and End move the selection while the list has the focus, and Escape asks to
 * close the inspector.
 */
Rectangle {
    id: root
    /** An `AdminLogModel`. */
    property var logs: null
    property string selectedId: ""
    /** Marks the first place where a message holds this text. */
    property string search: ""
    property string emptyText: ""
    readonly property alias list: list

    signal selected(var record)
    signal closeRequested()

    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: list.activeFocus ? DesktopTheme.focus.ringWidth : 1
    border.color: list.activeFocus ? DesktopTheme.focus.ringColor : DesktopTheme.color.border

    OpsFormat { id: fmt }

    function select(index) {
        root.selected(root.logs.records[index])
        list.positionViewAtIndex(index, ListView.Contain)
    }

    function levelColor(level) {
        if (["error", "critical", "alert", "emergency"].indexOf(level) >= 0) return DesktopTheme.color.destructive
        return level === "warning" ? DesktopTheme.color.warning : DesktopTheme.color.foreground
    }

    component Cell: DesktopText {
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        elide: Text.ElideRight
    }

    Row {
        id: header
        x: 10
        y: 6
        width: parent.width - 20
        height: 22
        Cell { width: 105; text: "Time" }
        Cell { width: 80; text: "Level" }
        Cell { width: 120; text: "Source" }
        Cell { width: Math.max(80, parent.width - 305); text: "Message" }
    }

    Rectangle {
        id: headerLine
        y: 30
        width: parent.width
        height: 1
        color: DesktopTheme.color.border
    }

    ListView {
        id: list
        objectName: "logsMessagesList"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerLine.bottom
        anchors.bottom: parent.bottom
        anchors.margins: 2
        clip: true
        activeFocusOnTab: true
        keyNavigationEnabled: false
        boundsBehavior: Flickable.StopAtBounds
        reuseItems: true
        model: root.logs
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
        // The inspector takes its height from the list.
        onHeightChanged: {
            const selected = root.logs ? root.logs.indexOf(root.selectedId) : -1
            if (selected >= 0) list.positionViewAtIndex(selected, ListView.Contain)
        }

        Keys.onPressed: event => {
            const last = root.logs.count - 1
            const current = root.logs.indexOf(root.selectedId)
            let target = -1
            if (event.key === Qt.Key_Escape && root.selectedId.length > 0) {
                event.accepted = true
                root.closeRequested()
                return
            }
            if (event.key === Qt.Key_Down) target = Math.min(last, current + 1)
            else if (event.key === Qt.Key_Up) target = Math.max(0, current - 1)
            else if (event.key === Qt.Key_Home) target = 0
            else if (event.key === Qt.Key_End) target = last
            else return
            event.accepted = true
            if (target >= 0 && target <= last) root.select(target)
        }

        delegate: Rectangle {
            id: row
            objectName: "logRow"
            required property string recordId
            required property int index
            readonly property var record: root.logs.record(row.recordId) || ({})
            readonly property bool isSelected: row.recordId === root.selectedId
            readonly property color ink: row.isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.foreground
            readonly property color faintInk: row.isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.mutedForeground
            // A row shows one line; a message can hold a whole stack trace.
            readonly property string message: fmt.safeText(String(row.record.message || "").slice(0, 2000)).replace(/\s+/g, " ")
            readonly property int matchAt: root.search.length > 0
                ? row.message.toLowerCase().indexOf(root.search.toLowerCase()) : -1

            width: list.width
            height: 30
            color: row.isSelected ? DesktopTheme.color.primary : "transparent"

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.bottom: parent.bottom
                height: 1
                color: DesktopTheme.color.border
                opacity: 0.5
            }

            Row {
                anchors.fill: parent
                anchors.leftMargin: 8
                anchors.rightMargin: 8

                Cell {
                    width: 105
                    anchors.verticalCenter: parent.verticalCenter
                    text: row.record.timestamp ? row.record.timestamp.slice(11, 23) : "Unknown"
                    mono: true
                    color: row.faintInk
                }
                Cell {
                    width: 80
                    anchors.verticalCenter: parent.verticalCenter
                    text: String(row.record.level || "")
                    mono: true
                    color: row.isSelected ? row.ink : root.levelColor(text)
                }
                Cell {
                    width: 120
                    anchors.verticalCenter: parent.verticalCenter
                    text: String(row.record.service || row.record.node || "")
                    mono: true
                    color: row.faintInk
                }
                Row {
                    id: messageRow
                    width: Math.max(80, parent.width - 305)
                    height: parent.height
                    clip: true

                    Cell {
                        id: before
                        anchors.verticalCenter: parent.verticalCenter
                        width: Math.min(implicitWidth, messageRow.width)
                        text: row.matchAt < 0 ? row.message : row.message.slice(0, row.matchAt)
                        mono: true
                        color: row.ink
                    }
                    Rectangle {
                        anchors.verticalCenter: parent.verticalCenter
                        visible: row.matchAt >= 0
                        width: match.implicitWidth
                        height: match.implicitHeight
                        color: DesktopTheme.color.warning
                        Cell {
                            id: match
                            objectName: "logRowMatch"
                            text: row.matchAt < 0 ? "" : row.message.slice(row.matchAt, row.matchAt + root.search.length)
                            mono: true
                            color: DesktopTheme.color.background
                        }
                    }
                    Cell {
                        anchors.verticalCenter: parent.verticalCenter
                        visible: row.matchAt >= 0
                        width: Math.max(0, messageRow.width - before.width - match.implicitWidth)
                        text: row.matchAt < 0 ? "" : row.message.slice(row.matchAt + root.search.length)
                        mono: true
                        color: row.ink
                    }
                }
            }

            MouseArea {
                anchors.fill: parent
                onClicked: {
                    list.forceActiveFocus()
                    root.select(row.index)
                }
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
}
