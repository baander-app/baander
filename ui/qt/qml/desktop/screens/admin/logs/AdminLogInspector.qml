import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The whole of one log message, below the list. */
Rectangle {
    id: root
    property var record: null
    property bool loading: false
    property string errorText: ""
    property string copyStatus: ""
    readonly property alias viewHeight: heightSlider.value

    signal closeRequested()
    signal retryRequested()

    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    onRecordChanged: root.copyStatus = ""
    Keys.onEscapePressed: root.closeRequested()

    OpsFormat { id: fmt }

    // The clipboard is reached through a text item; there is no QML type for it.
    TextEdit { id: clipboard; visible: false }

    function copyRaw() {
        clipboard.text = root.record.raw || ""
        clipboard.selectAll()
        clipboard.copy()
        root.copyStatus = "Copied raw record"
    }

    component Block: DesktopText {
        width: parent.width
        typeRole: DesktopTheme.text.caption
        mono: true
        color: DesktopTheme.color.foreground
        wrapMode: Text.WrapAnywhere
        elide: Text.ElideNone
    }
    component Heading: DesktopText {
        heading: true
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    Flow {
        id: header
        x: 12
        y: 10
        width: parent.width - 24
        spacing: 8

        DesktopText {
            height: closeButton.height
            verticalAlignment: Text.AlignVCenter
            text: "Log message"
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }
        DesktopButton {
            objectName: "logsInspectorCopy"
            text: "Copy raw record"
            iconName: "copy"
            size: "sm"
            variant: "outline"
            onClicked: root.copyRaw()
        }
        DesktopButton {
            id: closeButton
            objectName: "logsInspectorClose"
            text: "Close inspector"
            size: "sm"
            variant: "ghost"
            onClicked: root.closeRequested()
        }
        Row {
            height: closeButton.height
            spacing: 6
            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: "View height"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
            DesktopSlider {
                id: heightSlider
                objectName: "logsInspectorHeight"
                accessibleName: "View height"
                anchors.verticalCenter: parent.verticalCenter
                width: 120
                from: 180
                to: 440
                stepSize: 20
                value: 280
                live: true
                onMoved: value => heightSlider.value = value
            }
        }
        DesktopText {
            objectName: "logsInspectorStatus"
            height: closeButton.height
            verticalAlignment: Text.AlignVCenter
            visible: text.length > 0
            text: root.copyStatus || (root.loading ? "Loading full record..." : "")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    DesktopScrollArea {
        id: details
        objectName: "logsInspectorDetails"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: header.bottom
        anchors.bottom: parent.bottom
        anchors.topMargin: 8
        anchors.bottomMargin: 8
        readable: true
        Accessible.role: Accessible.Grouping
        Accessible.name: "Log message details"

        DesktopFocusRing { parent: details; control: details; inset: true }

        Column {
            x: 12
            width: parent.width - 24
            spacing: 8

            OpsNotice {
                width: parent.width
                text: root.errorText.length > 0 ? "Failed to load full record: " + root.errorText : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.retryRequested()
            }
            Block {
                objectName: "logsInspectorMessage"
                text: root.record ? root.record.message || "" : ""
                typeRole: DesktopTheme.text.bodySm
            }
            OpsNotice {
                width: parent.width
                text: root.record && root.record.truncated ? "This record reached the retained size limit." : ""
                kind: "warning"
            }

            Grid {
                width: parent.width
                columns: 2
                columnSpacing: 16
                rowSpacing: 6
                Repeater {
                    model: [
                        { label: "Time", field: "timestamp", mono: true },
                        { label: "Level", field: "level" },
                        { label: "Node", field: "node", mono: true },
                        { label: "Service", field: "service" },
                        { label: "Stream", field: "stream" },
                        { label: "Channel", field: "channel" },
                        { label: "Correlation ID", field: "correlationId", mono: true },
                        { label: "Source ID", field: "sourceId", mono: true }
                    ]
                    delegate: OpsKeyValue {
                        width: (parent.width - 16) / 2
                        label: modelData.label
                        value: root.record && root.record[modelData.field] || "—"
                        mono: modelData.mono === true
                    }
                }
            }

            Heading { text: "Context" }
            Block { text: root.record ? fmt.json(root.record.context) : "" }
            Heading { text: "Extra fields" }
            Block { text: root.record ? fmt.json(root.record.extra) : "" }
            Heading { text: "Raw record" }
            Block { text: root.record ? root.record.raw || "" : "" }
        }
    }
}
