import QtQuick

/** What a sidebar can list for the six media types, and how its items look and open. */
QtObject {
    id: root

    readonly property var mediaTypes: ["music", "movies", "tv", "podcasts", "concerts", "ebooks"]
    readonly property var mediaLabels: ({
        music: "Music", movies: "Movies", tv: "TV",
        podcasts: "Podcasts", concerts: "Concerts", ebooks: "Ebooks"
    })
    readonly property var iconOptions: [
        "home", "browse", "albums", "artists", "songs", "genres", "playlists", "favorites",
        "radio", "recommended", "movies", "tv", "podcasts", "concerts", "ebooks", "clock",
        "tag", "star", "play", "list-music", "mic-2", "book", "book-open", "layers",
        "sparkles", "trending-up", "users", "download", "settings", "equalizer"
    ]
    readonly property var typeOptions: [
        { label: "Page Link", value: "page_link" },
        { label: "Smart Filter", value: "smart_filter" },
        { label: "Panel Action", value: "panel_action" }
    ]

    function labelForMedia(media) {
        return root.mediaLabels[media] || String(media)
    }

    function routeForItem(item) {
        if (!item) return ""
        if (item.config && item.config.route !== undefined) return String(item.config.route)
        if (item.route !== undefined) return String(item.route)
        return ""
    }

    function displayIcon(name) {
        switch (String(name || "")) {
        case "_disc": return "browse"
        case "map-pin": return "browse"
        case "mic-2": return "artists"
        case "list-music": return "playlists"
        case "tag": return "genres"
        case "star": return "favorites"
        case "sparkles": return "recommended"
        case "book": return "ebooks"
        case "book-open": return "layers"
        default: return String(name || "browse")
        }
    }
}
