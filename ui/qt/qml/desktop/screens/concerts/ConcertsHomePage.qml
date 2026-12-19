import QtQuick

/** Concerts home: the server exposes only recent activity for this media type. */
ExtrasRecentHomePage {
    id: page
    routeName: "concerts.home"
    title: "Concerts"
    subtitle: "Your concert recordings"
    recentLabel: "Recently Watched"
    emptyText: "No concerts watched yet"
    iconName: "concerts"
    mediaType: "concerts"
    limit: 10
}
