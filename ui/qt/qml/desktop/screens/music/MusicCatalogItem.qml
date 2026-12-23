import QtQuick

/** What a card or row shows of an `album`, `artist` or `song` of the client core, and the page it opens. */
QtObject {
    id: root
    property string kind: "album"
    property var item: ({})
    property var router: null

    readonly property string publicId: String(root.item.publicId || "")
    readonly property string title: {
        if (root.kind === "artist") return String(root.item.name || "Unknown artist");
        return String(root.item.title || (root.kind === "album" ? "Untitled" : "Unknown"));
    }
    readonly property string subtitle: {
        if (root.kind === "song") return String(root.item.artistName || "");
        if (root.kind === "artist") {
            return [root.item.disambiguation, root.item.type, root.item.country].filter(part => !!part).join(" · ");
        }
        return String(root.item.artistName || root.item.year || root.item.type || "");
    }
    readonly property string artworkUrl: String(root.item.artworkUrl || "")
    readonly property string iconName: ({ album: "albums", artist: "artists", song: "music" })[root.kind]

    function open() {
        if (root.router) root.router.navigate("/music/" + root.kind + "s/" + encodeURIComponent(root.publicId));
    }
}
