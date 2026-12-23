import QtQuick
import Baander.DesktopTheme

/** What the span page draws: the rows of a waterfall, the texts of its axis and the colors of its bars. */
QtObject {
    function color(span) {
        let hash = 0
        for (const character of String(span.service || "")) hash = (hash * 31 + character.charCodeAt(0)) | 0
        return [DesktopTheme.color.chart3, DesktopTheme.color.chart4, DesktopTheme.color.chart5][Math.abs(hash) % 3]
    }

    function duration(us) {
        const value = Number(us)
        if (value === 0) return "0 µs"
        if (value > 0 && value < 100) return (value / 1000).toFixed(3) + " ms"
        return (value / 1000).toFixed(1) + " ms"
    }

    /** Places spans, in the given order, on the time they cover together. */
    function timeline(spans) {
        const start = spans.reduce((min, span) => Math.min(min, Number(span.start_time_us)), Infinity)
        const end = spans.reduce((max, span) => Math.max(max, Number(span.start_time_us) + Number(span.duration_us)), -Infinity)
        const total = spans.length > 0 ? end - start : 0
        const share = us => total > 0 ? us / total : 0
        return {
            duration: total,
            rows: spans.map(span => ({
                key: span.key,
                span: span,
                depth: 0,
                parentKey: "",
                childCount: 0,
                missingParent: false,
                offset: share(Number(span.start_time_us) - start),
                length: share(Number(span.duration_us))
            }))
        }
    }

    /** The waterfall of one trace: every span directly before its children. */
    function trace(spans, traceId) {
        const members = spans.filter(span => span.trace_id === traceId).sort((a, b) => a.trace.order - b.trace.order)
        const summary = members[0].trace.summary
        return {
            duration: summary.duration,
            summary: summary,
            rows: members.map(span => Object.assign({ key: span.key, span: span }, span.trace))
        }
    }
}
