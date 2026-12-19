import QtQuick

/**
 * The default web sidebar schemas and media selector labels for the desktop foundation.
 * Later sidebar customization can replace `sectionsFor()` without changing the shell.
 */
QtObject {
    id: root

    readonly property var mediaTypes: ["music", "movies", "tv", "podcasts", "concerts", "ebooks"]
    readonly property var mediaLabels: ({
        music: "Music", movies: "Movies", tv: "TV",
        podcasts: "Podcasts", concerts: "Concerts", ebooks: "Ebooks"
    })
    readonly property var mediaIcons: ({
        music: "music", movies: "movies", tv: "tv",
        podcasts: "podcasts", concerts: "concerts", ebooks: "ebooks"
    })
    readonly property var schemas: ({
        music: [
            { id: "music-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/music" },
                { label: "Browse", icon: "browse", route: "/music/browse" }
            ] },
            { id: "music-library", label: "Library", items: [
                { label: "Albums", icon: "albums", route: "/music/albums" },
                { label: "Artists", icon: "artists", route: "/music/artists" },
                { label: "Songs", icon: "songs", route: "/music/songs" },
                { label: "Genres", icon: "genres", route: "/music/genres" }
            ] },
            { id: "music-collections", label: "Collections", items: [
                { label: "Playlists", icon: "playlists", route: "/music/playlists" },
                { label: "Favorites", icon: "favorites", route: "/music/favorites" }
            ] },
            { id: "music-discover", label: "Discover", items: [
                { label: "Radio", icon: "radio", route: "/music/radio" },
                { label: "Recommended", icon: "recommended", route: "/music/recommended" }
            ] }
        ],
        movies: [
            { id: "movies-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/movies" },
                { label: "Browse", icon: "browse", route: "/movies/browse" }
            ] },
            { id: "movies-library", label: "Library", items: [
                { label: "All Movies", icon: "browse", route: "/movies/browse" },
                { label: "People", icon: "artists", route: "/movies/people" },
                { label: "Directors", icon: "artists", route: "/movies/directors" },
                { label: "Genres", icon: "genres", route: "/movies/genres" }
            ] },
            { id: "movies-collections", label: "Collections", items: [
                { label: "Collections", icon: "playlists", route: "/movies/collections" },
                { label: "Favorites", icon: "favorites", route: "/movies/favorites" }
            ] },
            { id: "movies-discover", label: "Discover", items: [
                { label: "Recently Watched", icon: "clock", route: "/movies/recent" }
            ] }
        ],
        tv: [
            { id: "tv-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/tv" },
                { label: "Browse", icon: "browse", route: "/tv/browse" }
            ] },
            { id: "tv-library", label: "Library", items: [
                { label: "Shows", icon: "browse", route: "/tv/shows" }
            ] }
        ],
        podcasts: [
            { id: "podcasts-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/podcasts" },
                { label: "Browse", icon: "browse", route: "/podcasts/browse" }
            ] },
            { id: "podcasts-library", label: "Library", items: [
                { label: "Podcasts", icon: "podcasts", route: "/podcasts" },
                { label: "Episodes", icon: "play", route: "/podcasts/episodes" }
            ] },
            { id: "podcasts-collections", label: "Collections", items: [
                { label: "Subscriptions", icon: "playlists", route: "/podcasts/subscriptions" }
            ] },
            { id: "podcasts-discover", label: "Discover", items: [
                { label: "Discover", icon: "recommended", route: "/podcasts/discover" },
                { label: "Trending", icon: "trending-up", route: "/podcasts/trending" }
            ] }
        ],
        concerts: [
            { id: "concerts-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/concerts" },
                { label: "Browse", icon: "browse", route: "/concerts/browse" }
            ] },
            { id: "concerts-library", label: "Library", items: [
                { label: "Concerts", icon: "concerts", route: "/concerts" },
                { label: "Venues", icon: "browse", route: "/concerts/venues" },
                { label: "Artists", icon: "artists", route: "/concerts/artists" }
            ] },
            { id: "concerts-discover", label: "Discover", items: [
                { label: "Nearby", icon: "browse", route: "/concerts/nearby" },
                { label: "Recommended", icon: "recommended", route: "/concerts/recommended" }
            ] }
        ],
        ebooks: [
            { id: "ebooks-quick-jump", label: "Quick Jump", items: [
                { label: "Home", icon: "home", route: "/ebooks" },
                { label: "Browse", icon: "browse", route: "/ebooks/browse" }
            ] },
            { id: "ebooks-library", label: "Library", items: [
                { label: "Books", icon: "ebooks", route: "/ebooks" },
                { label: "Authors", icon: "artists", route: "/ebooks/authors" },
                { label: "Series", icon: "layers", route: "/ebooks/series" }
            ] },
            { id: "ebooks-collections", label: "Collections", items: [
                { label: "Shelves", icon: "playlists", route: "/ebooks/shelves" },
                { label: "Reading Lists", icon: "book-open", route: "/ebooks/reading-lists" }
            ] },
            { id: "ebooks-discover", label: "Discover", items: [
                { label: "Recommended", icon: "recommended", route: "/ebooks/recommended" }
            ] }
        ]
    })

    function sectionsFor(media) {
        return root.schemas[media] || root.schemas.music;
    }

    function labelForMedia(media) {
        return root.mediaLabels[media] || String(media);
    }

    function iconForMedia(media) {
        return root.mediaIcons[media] || "music";
    }
}
