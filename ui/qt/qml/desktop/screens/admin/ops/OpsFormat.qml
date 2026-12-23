import QtQuick

/** Texts of the admin screens that depend on the clock and the time zone of this computer. */
QtObject {
    id: root

    function _pad(value, width) {
        let text = String(value)
        while (text.length < width) text = "0" + text
        return text
    }

    function _date(value) {
        if (value === null || value === undefined || value === "") return null
        const date = new Date(value)
        if (isNaN(date.getTime())) return null
        return date
    }

    function dateTime(value) {
        if (value === null || value === undefined || value === "") return "—"
        const date = root._date(value)
        if (date === null) return String(value)
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
            + " " + root._pad(date.getHours(), 2) + ":" + root._pad(date.getMinutes(), 2)
    }

    function time(value) {
        if (value === null || value === undefined || value === "") return "—"
        const date = root._date(value)
        if (date === null) return String(value)
        return root._pad(date.getHours(), 2) + ":" + root._pad(date.getMinutes(), 2)
            + ":" + root._pad(date.getSeconds(), 2)
    }

    function relative(value) {
        const date = root._date(value)
        if (date === null) return "—"
        const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000))
        if (seconds < 60) return "just now"
        if (seconds < 3600) return Math.floor(seconds / 60) + "m ago"
        if (seconds < 86400) return Math.floor(seconds / 3600) + "h ago"
        return Math.floor(seconds / 86400) + "d ago"
    }

    function json(value) {
        if (value === undefined) return "null"
        try { return JSON.stringify(value, null, 2) } catch (error) { return String(value) }
    }

    function todayIso() {
        const date = new Date()
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
    }

    function daysAgoIso(days) {
        const date = new Date(Date.now() - Number(days || 0) * 86400000)
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
    }
}
