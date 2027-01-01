import QtQuick

/** Every show of the member's libraries, with a search, an order and pages. */
CoverListPage {
    id: root
    routeName: "podcasts.shows"
    title: "All shows"
    things: "shows"
    orders: [{ value: "title_asc", label: "Title" }, { value: "latest_desc", label: "Newest episode" }]
    emptyTitle: "No podcasts yet"
    emptyDescription: subscribing.emptyText
    emptyActionText: subscribing.emptyActionText
    actionText: subscribing.offered ? "Subscribe" : ""
    notFoundTitle: "No show found"
    notFoundDescription: "No show has these words in its title or the name of its author."
    delegate: PodcastShowCard {
        show: JSON.parse(model.json)
        router: root.router
        corrections: podcastCorrections
    }

    readonly property alias subscribing: subscribing
    onActionRequested: subscribing.start()
    onEmptyActionRequested: subscribing.leadOn()

    PodcastSubscribing {
        id: subscribing
        client: root.client
        auth: root.auth
        router: root.router
    }

    PodcastCorrections {
        id: podcastCorrections
        client: root.client
        auth: root.auth
    }
}
