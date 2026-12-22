pragma Singleton
import QtQml

/** How long ago something happened, as a short text; after a week the date. */
QtObject {
    function format(iso) {
        const then = iso ? Date.parse(String(iso)) : NaN;
        if (isNaN(then)) return "";
        const minutes = Math.floor((Date.now() - then) / 60000);
        if (minutes < 1) return "just now";
        if (minutes < 60) return minutes + "m ago";
        if (minutes < 24 * 60) return Math.floor(minutes / 60) + "h ago";
        if (minutes < 7 * 24 * 60) return Math.floor(minutes / (24 * 60)) + "d ago";
        return new Date(then).toLocaleDateString(Qt.locale(), Locale.ShortFormat);
    }
}
