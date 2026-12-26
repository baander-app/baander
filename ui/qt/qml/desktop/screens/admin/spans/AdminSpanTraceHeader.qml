import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What a trace is: its first span, its figures, and all of its spans in one small chart. */
Column {
    id: root
    /** What `AdminSpanFormat.trace()` returned. */
    property var trace: ({ duration: 0, rows: [] })

    readonly property var summary: root.trace.summary || null
    readonly property var facts: root.summary === null ? [] : [
        { label: "Start", value: root.summary.startText },
        { label: "Duration", value: root.summary.durationText },
        { label: "Services", value: String(root.summary.services) },
        { label: "Depth", value: String(root.summary.depth) },
        { label: "Spans", value: String(root.summary.spans) }
    ]

    spacing: 8

    AdminSpanFormat { id: spanFormat }

    DesktopText {
        objectName: "spanTraceTitle"
        width: parent.width
        text: root.summary ? root.summary.title : ""
        heading: true
        typeRole: DesktopTheme.text.subtitle
        color: DesktopTheme.color.foreground
        elide: Text.ElideRight
    }

    DesktopText {
        width: parent.width
        visible: root.summary !== null && root.summary.rootMissing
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
