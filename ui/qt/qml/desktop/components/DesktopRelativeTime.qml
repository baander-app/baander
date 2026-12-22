pragma Singleton
import QtQml

/** Dates and how long ago something happened, as short texts. */
QtObject {
    id: root

    /** The day in the system's short form, and nothing for an unreadable date. */
    function date(iso) {
        const then = iso ? Date.parse(String(iso)) : NaN;
        return isNaN(then) ? "" : new Date(then).toLocaleDateString(Qt.locale(), Locale.ShortFormat);
    }

    /** How long ago it was, and after a week the day. */
    function format(iso) {
        const then = iso ? Date.parse(String(iso)) : NaN;
        if (isNaN(then)) return "";
        const minutes = Math.floor((Date.now() - then) / 60000);
        if (minutes < 1) return "just now";
        if (minutes < 60) return minutes + "m ago";
        if (minutes < 24 * 60) return Math.floor(minutes / 60) + "h ago";
        if (minutes < 7 * 24 * 60) return Math.floor(minutes / (24 * 60)) + "d ago";
        return root.date(iso);
    }
}
