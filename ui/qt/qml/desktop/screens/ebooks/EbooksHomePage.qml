import QtQuick

/** Ebooks home: the server exposes only recent activity for this media type. */
ExtrasRecentHomePage {
    id: page
    routeName: "ebooks.home"
    title: "Ebooks"
    subtitle: "Your book collection"
    recentLabel: "Recently Read"
    emptyText: "No books read yet"
    iconName: "ebooks"
    mediaType: "ebooks"
    limit: 10
}
