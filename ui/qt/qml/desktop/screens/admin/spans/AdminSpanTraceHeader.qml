import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What a trace is: its first span, its figures, and all of its spans in one small chart. */
Column {
    id: root
    /** What `AdminSpanFormat.trace()` returned. */
    property var trace: ({ start: 0, duration: 0, rows: [] })

    readonly property var first: root.trace.rows.find(row => row.depth === 0 && !row.missingParent) || root.trace.rows[0]
    readonly property var facts: root.trace.rows.length === 0 ? [] : [
        { label: "Start", value: spanFormat.time(root.trace.start) },
        { label: "Duration", value: spanFormat.duration(root.trace.duration) },
        { label: "Services", value: String(new Set(root.trace.rows.map(row => row.span.service)).size) },
        { label: "Depth", value: String(1 + root.trace.rows.reduce((max, row) => Math.max(max, row.depth), 0)) },
        { label: "Spans", value: String(root.trace.rows.length) }
    ]

    spacing: 8

    AdminSpanFormat { id: spanFormat }

    DesktopText {
        objectName: "spanTraceTitle"
        width: parent.width
        text: root.first ? root.first.span.service + ": " + root.first.span.operation_name + "  " + root.first.span.trace_id.slice(0, 7) : ""
        typeRole: DesktopTheme.text.subtitle
        color: DesktopTheme.color.foreground
        elide: Text.ElideRight
    }

    DesktopText {
        width: parent.width
        visible: root.first !== undefined && root.first.missingParent
        text: "Root span unavailable in the retained snapshot; showing the entry span."
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    Flow {
        width: parent.width
        spacing: 20
        Repeater {
            model: root.facts
            delegate: Row {
                spacing: 6
                DesktopText { text: modelData.label; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                DesktopText { objectName: "spanFact-" + modelData.label; text: modelData.value; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.foreground }
            }
        }
    }

    Rectangle {
        id: chart
        width: parent.width
        height: 48
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border
        clip: true

        Repeater {
            model: root.trace.rows
            delegate: Rectangle {
                readonly property real step: (chart.height - 8) / root.trace.rows.length
                x: 4 + Math.min(chart.width - 8 - width, (chart.width - 8) * modelData.offset)
                y: 4 + index * step
                width: Math.max(2, (chart.width - 8) * modelData.length)
                height: Math.max(1, Math.min(4, step - 1))
                color: spanFormat.color(modelData.span)
            }
        }
    }
}
