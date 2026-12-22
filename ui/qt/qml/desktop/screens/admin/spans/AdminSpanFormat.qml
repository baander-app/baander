import QtQuick
import Baander.DesktopTheme

/** What the span page derives from recorded spans: rows of a waterfall, texts and colors. */
QtObject {
    id: root

    readonly property var kinds: ["Internal", "Client", "Server", "Producer", "Consumer"]

    function key(span) { return span.trace_id + ":" + span.span_id }

    function httpStatus(span) {
        const value = span.attributes ? span.attributes["http.response.status_code"] : undefined
        return typeof value === "number" || typeof value === "string" ? String(value) : ""
    }

    function isError(span) {
        return String(span.status_code || "").toLowerCase() === "error" || Number(root.httpStatus(span)) >= 400
    }

    function errorLabel(span) {
        if (!root.isError(span)) return ""
        return Number(root.httpStatus(span)) >= 400 ? "Error " + root.httpStatus(span) : "Error"
    }

    function kindName(span) {
        const kind = String(span.kind === undefined || span.kind === null ? "" : span.kind)
        return root.kinds[Number(kind)] !== undefined && kind.length > 0 ? root.kinds[Number(kind)] : kind
    }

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

    /** A time in UTC with its microseconds, which a `Date` does not hold. */
    function time(us) {
        const value = Number(us)
        return new Date(Math.floor(value / 1000)).toISOString().slice(0, 23).replace("T", " ")
            + String(Math.floor(value) % 1000).padStart(3, "0") + " UTC"
    }

    function byStart(a, b) {
        return Number(a.start_time_us) - Number(b.start_time_us) || String(a.span_id).localeCompare(String(b.span_id))
    }

    /** Places spans, in the given order, on the time they cover together. */
    function timeline(spans) {
        const start = spans.reduce((min, span) => Math.min(min, Number(span.start_time_us)), Infinity)
        const end = spans.reduce((max, span) => Math.max(max, Number(span.start_time_us) + Number(span.duration_us)), -Infinity)
        const total = spans.length > 0 ? end - start : 0
        const share = us => total > 0 ? us / total : 0
        return {
            start: spans.length > 0 ? start : 0,
            duration: total,
            rows: spans.map(span => ({
                key: root.key(span),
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

    /**
     * The waterfall of one trace: every span directly before its children. A span whose parent was not retained is a
     * root, and spans that name each other as parents follow in the order of their start.
     */
    function trace(spans, traceId) {
        const members = spans.filter(span => span.trace_id === traceId).sort(root.byStart)
        const byId = new Map(members.map(span => [span.span_id, span]))
        const children = new Map(members.map(span => [span.span_id, []]))
        const roots = []
        for (const span of members) {
            if (span.parent_span_id && byId.has(span.parent_span_id)) children.get(span.parent_span_id).push(span)
            else roots.push(span)
        }
        const placed = new Map()
        const order = []
        const place = (span, depth) => {
            // Its own stack, as a trace can be deeper than the call stack.
            const open = [[span, depth]]
            while (open.length > 0) {
                const [next, level] = open.pop()
                if (placed.has(next.span_id)) continue
                placed.set(next.span_id, level)
                order.push(next)
                for (const child of children.get(next.span_id).slice().reverse()) open.push([child, level + 1])
            }
        }
        for (const span of roots) place(span, 0)
        for (const span of members) place(span, 0)
        const result = root.timeline(order)
        for (const row of result.rows) {
            const span = row.span
            row.depth = placed.get(span.span_id)
            row.childCount = children.get(span.span_id).length
            row.missingParent = !!span.parent_span_id && !byId.has(span.parent_span_id)
            if (row.depth > 0) row.parentKey = root.key(byId.get(span.parent_span_id))
        }
        return result
    }
}
