import QtQuick

MusicCatalogPage {
    objectName: "musicAlbumsPage"
    routeName: "music.albums"
    title: "Albums"
    subtitle: "Browse albums in the music library."
    kind: "album"
    sortOptions: [
        { label: "Name A-Z", value: "name_asc", sort: "title", order: "asc" },
        { label: "Name Z-A", value: "name_desc", sort: "title", order: "desc" },
        { label: "Artist A-Z", value: "artist_asc", sort: "artist", order: "asc" },
        { label: "Newest first", value: "year_desc", sort: "year", order: "desc" },
        { label: "Oldest first", value: "year_asc", sort: "year", order: "asc" }
    ]
}
