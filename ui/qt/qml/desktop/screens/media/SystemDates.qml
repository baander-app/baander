pragma Singleton
import QtQuick

/** How this computer writes the day or the month of an issue or an episode, as the client core takes it. */
QtObject {
    id: root
    readonly property var words: root.wordsOf(Qt.locale())

    /** How many minutes this computer's clock is ahead of UTC now. */
    function utcOffset() { return -new Date().getTimezoneOffset(); }

    /**
     * The only pattern of Qt that writes out the month has the weekday too, which an issue does not name. Unicode's
     * locale data has the patterns without it, and those come out of it here.
     */
    function wordsOf(locale) {
        const written = root.partsOf(locale.dateFormat(Locale.LongFormat));
        const day = root.without(written, written.findIndex(part => /^ddd/.test(part.text)));
        const month = root.without(day, day.findIndex(part => part.field === "d"));
        const names = Array.from({ length: 12 }, (_, index) => index);
        return {
            day: day.map(part => part.text).join(""),
            month: month.map(part => part.text === "MMMM" ? "LLLL" : part.text).join(""),
            months: names.map(index => locale.monthName(index, Locale.LongFormat)),
            monthsAlone: names.map(index => locale.standaloneMonthName(index, Locale.LongFormat)),
            shortMonths: names.map(index => locale.monthName(index, Locale.ShortFormat))
        };
    }

    /** A pattern as its fields, each a run of one letter, and the text between them. */
    function partsOf(pattern) {
        return pattern.match(/'[^']*'|([A-Za-z])\1*|[^A-Za-z']+/g)
            .map(text => ({ text: text, field: /^[A-Za-z]/.test(text) ? text.charAt(0) : "" }));
    }

    /**
     * The pattern without one of its fields. The text up to the next field goes with it; after the last field that is
     * all, and of the text before it what only separates the two.
     */
    function without(parts, index) {
        if (index < 0) return parts;
        const next = parts.findIndex((part, at) => at > index && part.field.length > 0);
        if (next >= 0) return parts.slice(0, index).concat(parts.slice(next));
        const kept = parts.slice(0, index);
        const last = kept.pop();
        return last.field.length > 0 ? kept.concat([last]) : kept.concat([{ text: last.text.replace(/[\s,،]+$/, ""), field: "" }]);
    }
}
