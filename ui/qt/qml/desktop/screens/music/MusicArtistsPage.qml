import QtQuick

MusicCatalogPage {
    objectName: "musicArtistsPage"
    routeName: "music.artists"
    title: "Artists"
    subtitle: "Browse artists in the music library."
    kind: "artist"
    sortOptions: [
        { label: "Name A-Z", value: "name_asc", sort: "name", order: "asc" },
        { label: "Name Z-A", value: "name_desc", sort: "name", order: "desc" }
    ]
}
