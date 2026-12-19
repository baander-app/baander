import QtQuick

/** Default web sidebar schemas for the six media types and helpers for the sidebar editor. */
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
        "sparkles", "trending-up", "users", "settings", "equalizer"
    ]
    readonly property var typeOptions: [
        { label: "Page Link", value: "page_link" },
        { label: "Smart Filter", value: "smart_filter" },
        { label: "Panel Action", value: "panel_action" }
    ]

    readonly property var schemas: ({
        music: {
            mediaType: "music",
            sections: [
                { id: "music-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "music-home", type: "page_link", label: "Home", icon: "home", config: { route: "/music" } },
                    { id: "music-browse", type: "page_link", label: "Browse", icon: "browse", config: { route: "/music/browse" } }
                ] },
                { id: "music-library", label: "Library", type: "navigation", items: [
                    { id: "music-albums", type: "page_link", label: "Albums", icon: "albums", config: { route: "/music/albums" } },
                    { id: "music-artists", type: "page_link", label: "Artists", icon: "artists", config: { route: "/music/artists" } },
                    { id: "music-songs", type: "page_link", label: "Songs", icon: "songs", config: { route: "/music/songs" } },
                    { id: "music-genres", type: "page_link", label: "Genres", icon: "genres", config: { route: "/music/genres" } }
                ] },
                { id: "music-collections", label: "Collections", type: "navigation", items: [
                    { id: "music-playlists", type: "page_link", label: "Playlists", icon: "playlists", config: { route: "/music/playlists" } },
                    { id: "music-favorites", type: "page_link", label: "Favorites", icon: "favorites", config: { route: "/music/favorites" } }
                ] },
                { id: "music-discover", label: "Discover", type: "navigation", items: [
                    { id: "music-radio", type: "page_link", label: "Radio", icon: "radio", config: { route: "/music/radio" } }
                ] }
            ]
        },
        movies: {
            mediaType: "movies",
            sections: [
                { id: "movies-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "movies-home", type: "page_link", label: "Home", icon: "home", config: { route: "/movies" } },
                    { id: "movies-browse", type: "page_link", label: "Browse", icon: "browse", config: { route: "/movies/browse" } }
                ] },
                { id: "movies-library", label: "Library", type: "navigation", items: [
                    { id: "movies-items", type: "page_link", label: "All Movies", icon: "browse", config: { route: "/movies/browse" } },
                    { id: "movies-people", type: "page_link", label: "People", icon: "artists", config: { route: "/movies/people" } },
                    { id: "movies-directors", type: "page_link", label: "Directors", icon: "artists", config: { route: "/movies/directors" } },
                    { id: "movies-genres", type: "page_link", label: "Genres", icon: "genres", config: { route: "/movies/genres" } }
                ] },
                { id: "movies-collections", label: "Collections", type: "navigation", items: [
                    { id: "movies-collections-page", type: "page_link", label: "Collections", icon: "playlists", config: { route: "/movies/collections" } },
                    { id: "movies-favorites", type: "page_link", label: "Favorites", icon: "favorites", config: { route: "/movies/favorites" } }
                ] },
                { id: "movies-discover", label: "Discover", type: "navigation", items: [
                    { id: "movies-recently-watched", type: "page_link", label: "Recently Watched", icon: "clock", config: { route: "/movies/recent" } }
                ] }
            ]
        },
        tv: {
            mediaType: "tv",
            sections: [
                { id: "tv-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "tv-home", type: "page_link", label: "Home", icon: "home", config: { route: "/tv" } },
                    { id: "tv-browse", type: "page_link", label: "Browse", icon: "browse", config: { route: "/tv/browse" } }
                ] },
                { id: "tv-library", label: "Library", type: "navigation", items: [
                    { id: "tv-shows", type: "page_link", label: "Shows", icon: "browse", config: { route: "/tv/shows" } }
                ] },
                { id: "tv-member-libraries", label: "TV libraries", type: "tv-libraries", items: [] }
            ]
        },
        podcasts: {
            mediaType: "podcasts",
            sections: [
                { id: "podcasts-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "podcasts-home", type: "page_link", label: "Home", icon: "home", config: { route: "/podcasts" } }
                ] }
            ]
        },
        concerts: {
            mediaType: "concerts",
            sections: [
                { id: "concerts-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "concerts-home", type: "page_link", label: "Home", icon: "home", config: { route: "/concerts" } }
                ] }
            ]
        },
        ebooks: {
            mediaType: "ebooks",
            sections: [
                { id: "ebooks-quick-jump", label: "Quick Jump", type: "navigation", items: [
                    { id: "ebooks-home", type: "page_link", label: "Home", icon: "home", config: { route: "/ebooks" } }
                ] }
            ]
        }
    })

    function clone(value) {
        return JSON.parse(JSON.stringify(value))
    }

    function defaultSchema(media) {
        const source = root.schemas[media] || root.schemas.music
        return root.clone(source)
    }

    function defaultSections(media) {
        return root.defaultSchema(media).sections
    }

    function sectionsFromSchema(schema, media) {
        if (schema && Array.isArray(schema.sections) && schema.sections.length > 0) {
            return root.clone(schema.sections)
        }
        return root.defaultSections(media)
    }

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
