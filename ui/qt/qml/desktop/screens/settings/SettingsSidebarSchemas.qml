import QtQuick

/** What a sidebar can list for each media type, and how its items open. */
QtObject {
    id: root

    readonly property var mediaTypes: ["music", "movies", "tv", "podcasts", "audiobooks", "concerts", "ebooks"]
    readonly property var mediaLabels: ({
        music: "Music", movies: "Movies", tv: "TV",
        podcasts: "Podcasts", audiobooks: "Audiobooks", concerts: "Concerts", ebooks: "Reading"
    })
    /** The names that the web app offers too, which are Lucide's. */
    readonly property var iconOptions: [
        "home", "compass", "layout-grid", "disc", "user-round", "mic-2", "audio-lines", "music", "tag", "list-music",
        "star", "sparkles", "radio", "play", "trending-up", "map-pin", "book", "book-open", "bookmark", "layers",
        "library", "settings", "sliders-horizontal", "search", "clock", "film", "clapperboard", "tv", "podcast",
        "users", "download"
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
}
