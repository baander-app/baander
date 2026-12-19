import QtQuick

/** Podcasts home: the server exposes only recent activity for this media type. */
ExtrasRecentHomePage {
    id: page
    routeName: "podcasts.home"
    title: "Podcasts"
    subtitle: "Your podcast subscriptions"
    recentLabel: "Recently Played"
    emptyText: "No podcasts played yet"
    iconName: "podcasts"
    mediaType: "podcasts"
    limit: 10
}
