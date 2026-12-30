import Baander.Components
import "titles.js" as Titles

/** The start page of the movies or of the series: what the member goes on with, and titles of the library. */
StartPage {
    id: root
    /** The core's rows, each with `id`, `title`, `kind` (`begun`, `movie` or `series`) and `items`. */
    property var titleRows: []

    /** Something to go on with. */
    signal begunActivated(var item)
    signal titleActivated(string kind, string publicId)

    rows: Array.from(root.titleRows).map(row => ({
        id: row.id,
        title: row.title,
        shape: row.kind === "begun" ? "wide" : "poster",
        kind: row.kind,
        items: Array.from(row.items).map(row.kind === "begun" ? Titles.begunTileOf : Titles.tileOf)
    }))

    onActivated: function(rowId, index, item) {
        const kind = root.rows.find(row => row.id === rowId).kind;
        if (kind === "begun") root.begunActivated(item.source);
        else root.titleActivated(kind, item.source.publicId);
    }
}
