import QtQuick

/**
 * The fields an administrator edits, by kind of item, in the sections and with the labels of the web form. `type` is
 * `text` when it is absent, `textarea`, `number`, `select` or `toggle`. The server refuses an empty `required` field.
 */
QtObject {
    id: root

    readonly property var externalIds: ({ label: "External IDs", fields: [{ key: "mbid", label: "MusicBrainz", readOnly: true }] })
    readonly property var schema: ({
        song: { label: "Song", sections: [
            { label: "Song", fields: [
                { key: "title", label: "Title", placeholder: "Song title", required: true, lockable: true },
                { key: "track", label: "Track", type: "number", placeholder: "#" },
                { key: "disc", label: "Disc", type: "number", placeholder: "#" },
                { key: "year", label: "Year", type: "number", placeholder: "Year" }
            ] },
            { label: "Details", fields: [
                { key: "comment", label: "Comment", placeholder: "Comment" },
                { key: "lyrics", label: "Lyrics", type: "textarea", placeholder: "Lyrics" },
                { key: "explicit", label: "Explicit", type: "toggle" }
            ] },
            { label: "File", fields: [
                { key: "path", label: "Path", readOnly: true },
                { key: "bitrate", label: "Bitrate", readOnly: true, format: value => Math.round(value / 1000) + " kbps" }
            ] },
            root.externalIds
        ] },
        album: { label: "Album", sections: [
            { label: "Album", fields: [
                { key: "title", label: "Title", placeholder: "Album title", required: true, lockable: true },
                { key: "type", label: "Type", type: "select", required: true, lockable: true, options: [
                    { value: "album", label: "Album" },
                    { value: "single", label: "Single" },
                    { value: "ep", label: "EP" },
                    { value: "compilation", label: "Compilation" },
                    { value: "soundtrack", label: "Soundtrack" },
                    { value: "live", label: "Live" },
                    { value: "remix", label: "Remix" },
                    { value: "other", label: "Other" }
                ] },
                { key: "year", label: "Year", type: "number", placeholder: "Year" }
            ] },
            { label: "Publisher", fields: [
                { key: "label", label: "Label", placeholder: "Record label" },
                { key: "catalogNumber", label: "Catalog #", placeholder: "Catalog number" },
                { key: "barcode", label: "Barcode", placeholder: "Barcode" }
            ] },
            { label: "Region", fields: [
                { key: "country", label: "Country", placeholder: "Country" },
                { key: "language", label: "Language", placeholder: "Language" }
            ] },
            { label: "Notes", fields: [
                { key: "disambiguation", label: "Disambiguation", placeholder: "Disambiguation" },
                { key: "annotation", label: "Annotation", type: "textarea", placeholder: "Notes about this release" }
            ] },
            root.externalIds
        ] },
        artist: { label: "Artist", sections: [
            { label: "Artist", fields: [
                { key: "name", label: "Name", placeholder: "Artist name", required: true, lockable: true },
                { key: "type", label: "Type", type: "select", options: [
                    { value: "", label: "—" },
                    { value: "person", label: "Person" },
                    { value: "group", label: "Group" },
                    { value: "other", label: "Other" },
                    { value: "character", label: "Character" }
                ] }
            ] },
            { label: "Details", fields: [
                { key: "country", label: "Country", placeholder: "Country" },
                { key: "gender", label: "Gender", placeholder: "Gender" },
                { key: "sortName", label: "Sort Name", placeholder: "Sort as" },
                { key: "disambiguation", label: "Disambiguation", placeholder: "Disambiguation" }
            ] },
            { label: "Biography", fields: [
                { key: "biography", label: "Biography", type: "textarea", placeholder: "Artist biography" }
            ] },
            root.externalIds
        ] }
    })

    function has(kind) { return kind in root.schema; }
    function label(kind) { return root.has(kind) ? root.schema[kind].label : ""; }
    function sections(kind) { return root.has(kind) ? root.schema[kind].sections : []; }
    function fields(kind) { return root.sections(kind).reduce((fields, section) => fields.concat(section.fields), []); }
    function field(kind, key) { return root.fields(kind).find(field => field.key === key) || null; }

    /** A value as the form shows it. */
    function text(kind, key, value) {
        if (key === "lockedFields") {
            const labels = value.map(locked => (root.field(kind, locked) || { label: locked }).label);
            return labels.length > 0 ? labels.join(", ") : "None";
        }
        const field = root.field(kind, key);
        if (typeof value === "boolean") return value ? "Yes" : "No";
        const option = (field.options || []).find(option => option.value === value);
        return option ? option.label : String(value ?? "");
    }
}
