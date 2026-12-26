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
    border.width: 1
    border.color: DesktopTheme.color.border

    onSelectedIdChanged: list.currentIndex = root.logs ? root.logs.indexOf(root.selectedId) : -1

    function select(index) {
        root.selected(root.logs.records[index])
        list.positionViewAtIndex(index, ListView.Contain)
    }

    function levelColor(level) {
        if (["error", "critical", "alert", "emergency"].indexOf(level) >= 0) return DesktopTheme.color.destructive
        return level === "warning" ? DesktopTheme.color.warning : DesktopTheme.color.foreground
    }

    // The message is what the list is for. A narrow list leaves out the source, then the level; the inspector has both.
    readonly property int timeWidth: DesktopTheme.scaled(105)
    readonly property int levelWidth: root.width >= DesktopTheme.scaled(430) ? DesktopTheme.scaled(80) : 0
    readonly property int sourceWidth: root.width >= DesktopTheme.scaled(600) ? DesktopTheme.scaled(120) : 0
    readonly property int besideMessage: root.timeWidth + root.levelWidth + root.sourceWidth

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
        height: DesktopTheme.scaled(22)
        Cell { width: root.timeWidth; text: "Time" }
        Cell { width: root.levelWidth; visible: width > 0; text: "Level" }
        Cell { width: root.sourceWidth; visible: width > 0; text: "Source" }
        Cell { width: parent.width - root.besideMessage; text: "Message" }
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
        highlightFollowsCurrentItem: false
        currentIndex: -1
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        Accessible.role: Accessible.List
        Accessible.name: "Log messages"

        // The inspector takes its height from the list.
        onHeightChanged: {
            const selected = root.logs ? root.logs.indexOf(root.selectedId) : -1
            if (selected >= 0) list.positionViewAtIndex(selected, ListView.Contain)
        }

        Keys.onPressed: event => {
            if (event.key === Qt.Key_Escape && root.selectedId.length > 0) {
                event.accepted = true
                root.closeRequested()
                return
            }
            const target = DesktopKeys.rowFor(event, root.logs.indexOf(root.selectedId), root.logs.count)
            if (target < 0) return
            event.accepted = true
            root.select(target)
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
            readonly property string message: row.record.line || ""
            readonly property int matchAt: root.search.length > 0
                ? row.message.toLowerCase().indexOf(root.search.toLowerCase()) : -1

            width: list.width
            height: DesktopTheme.scaled(30)

            Accessible.role: Accessible.ListItem
            Accessible.name: [row.record.level, row.record.service || row.record.node, row.message, row.record.timestamp]
                .filter(part => part).join(", ")
            Accessible.focusable: true
            Accessible.selectable: true
            Accessible.selected: row.isSelected
            Accessible.onPressAction: root.select(row.index)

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
                    width: root.timeWidth
                    anchors.verticalCenter: parent.verticalCenter
                    text: row.record.timestamp ? row.record.timestamp.slice(11, 23) : "Unknown"
                    mono: true
                    color: row.isSelected || root.levelWidth > 0 ? row.faintInk : root.levelColor(String(row.record.level || ""))
                }
                Cell {
                    width: root.levelWidth
                    visible: width > 0
                    anchors.verticalCenter: parent.verticalCenter
                    text: String(row.record.level || "")
                    mono: true
                    color: row.isSelected ? row.ink : root.levelColor(text)
                }
                Cell {
                    width: root.sourceWidth
                    visible: width > 0
                    anchors.verticalCenter: parent.verticalCenter
                    text: String(row.record.service || row.record.node || "")
                    mono: true
                    color: row.faintInk
                }
                Row {
                    id: messageRow
                    width: Math.max(0, parent.width - root.besideMessage)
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
                cursorShape: Qt.PointingHandCursor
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

    DesktopFocusRing { control: list; inset: true; controlRadius: root.radius }
}
