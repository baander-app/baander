import QtQuick

/** Dates as the account and settings lists show them; an unreadable date is an empty string. */
QtObject {
    id: root

    function day(iso) {
        const then = Date.parse(String(iso))
        return isNaN(then) ? "" : new Date(then).toLocaleDateString(Qt.locale(), "MMM d, yyyy")
    }

    function relative(iso) {
        const then = Date.parse(String(iso))
        if (isNaN(then)) return ""
        const days = Math.floor((Date.now() - then) / 86400000)
        if (days < 1) return "today"
        if (days === 1) return "yesterday"
        return days < 30 ? days + "d ago" : root.day(iso)
    }
}
