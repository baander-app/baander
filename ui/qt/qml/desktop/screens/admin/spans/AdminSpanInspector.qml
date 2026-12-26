import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Everything that was recorded of one span. */
Rectangle {
    id: root
    property var span: null

    signal closeRequested()

    readonly property var facts: root.span === null ? [] : [
        { label: "Service", value: String(root.span.service) },
        { label: "Duration", value: root.span.durationText + " (" + root.span.duration_us + " µs)" },
        { label: "Start offset", value: root.span.trace.offsetText },
        { label: "Start time", value: root.span.startText, mono: true },
        { label: "Trace ID", value: String(root.span.trace_id), mono: true },
        { label: "Span ID", value: String(root.span.span_id), mono: true },
        { label: "Parent span ID", value: root.span.parent_span_id || "None", mono: true },
        { label: "Kind", value: root.span.kindName },
        { label: "HTTP status", value: root.span.httpStatus || "None" },
        { label: "Telemetry status", value: String(root.span.status_code || "") },
        { label: "Status message", value: root.span.status_message || "None" },
        { label: "Source", mono: true, value: root.span.sourceText || "Not available" }
    ]
    readonly property var attributes: root.span && root.span.attributes ? root.span.attributes : ({})

    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border
    Keys.onEscapePressed: root.closeRequested()

    OpsFormat { id: fmt }

    DesktopText {
        x: 12
        anchors.verticalCenter: closeButton.verticalCenter
        width: parent.width - closeButton.width - 32
        text: root.span ? root.span.operation_name : ""
        heading: true
        typeRole: DesktopTheme.text.subtitle
        color: DesktopTheme.color.foreground
        elide: Text.ElideRight
    }
    DesktopButton {
        id: closeButton
        objectName: "spansInspectorClose"
        anchors.right: parent.right
        anchors.rightMargin: 12
        y: 8
        text: "Close inspector"
        size: "sm"
        variant: "ghost"
        onClicked: root.closeRequested()
    }

    DesktopScrollArea {
        id: details
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: closeButton.bottom
        anchors.bottom: parent.bottom
        anchors.topMargin: 6
        anchors.bottomMargin: 8
        readable: true
        Accessible.role: Accessible.Grouping
        Accessible.name: "Span details"

        DesktopFocusRing { parent: details; control: details; inset: true }

        Column {
            x: 12
            width: parent.width - 24
            spacing: 8

            Grid {
                width: parent.width
                columns: Math.max(1, Math.min(3, Math.floor(width / 240)))
                columnSpacing: 16
                rowSpacing: 6
                Repeater {
                    model: root.facts
                    delegate: OpsKeyValue {
                        width: (parent.width - (parent.columns - 1) * 16) / parent.columns
                        label: modelData.label
                        value: modelData.value
                        mono: modelData.mono === true
                    }
                }
            }

            DesktopText {
                text: "Attributes"
                heading: true
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
            DesktopText {
                visible: Object.keys(root.attributes).length === 0
                text: "No attributes recorded."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
            Repeater {
                model: Object.keys(root.attributes)
                delegate: OpsKeyValue {
                    readonly property var held: root.attributes[modelData]
                    width: parent.width
                    label: modelData
                    value: typeof held === "string" ? held : fmt.json(held)
                    mono: true
                }
            }
        }
    }
}
