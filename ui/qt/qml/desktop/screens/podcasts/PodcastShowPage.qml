import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A show with its episodes under their seasons, in the order that the member chose for it, and a search in their titles.
 * The route has the words and the page.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "podcasts.show"
    property bool selfNavigating: false
    property string queryText: ""
    /** The speed that was chosen, null for the default one, until the server's answer has it. A second step starts from it. */
    property var chosenSpeed: undefined

    readonly property string showId: String(root.params.publicId || "")
    readonly property var podcast: showRead.value || ({})
    readonly property var choice: root.podcast.choice || ({ oldestFirst: false, speed: null })
    readonly property string title: root.podcast.title || "Podcast"

    readonly property alias showRead: showRead
    readonly property alias episodes: episodesRead
    readonly property alias header: header
    readonly property alias detailsButton: detailsButton
    readonly property alias searchField: searchField
    readonly property alias orderBox: orderBox
    readonly property alias speed: speed
    readonly property alias seasons: seasons
    readonly property alias stateView: stateView
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function goBack() {
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(PodcastRoutes.shows);
    }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        searchField.text = root.queryText;
        episodesRead.page = Math.max(1, Math.floor(Number(query.page)) || 1);
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        episodesRead.page = page;
        const parts = (root.queryText.length > 0 ? ["q=" + encodeURIComponent(root.queryText)] : []).concat(page > 1 ? ["page=" + page] : []);
        root.selfNavigating = true;
        try {
            root.router.navigate(root.router.path + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    function change(name, choice, then) {
        changing.call(name, Object.assign({ showId: root.showId }, choice), answer => {
            if (answer.ok) return then ? then() : undefined;
            root.chosenSpeed = undefined;
            DesktopToasts.refused(answer);
        });
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: showRead
        client: root.client
        name: root.showId.length > 0 ? "podcasts.show" : ""
        parameters: ({ showId: root.showId })
        onChanged: if (!changing.busy) root.chosenSpeed = undefined
    }

    ClientRead {
        id: episodesRead
        client: root.client
        name: root.showId.length > 0 ? "podcasts.episodesBySeason" : ""
        parameters: ({ showId: root.showId, q: root.queryText, dates: SystemDates.words })
    }

    ClientRead {
        id: defaultSpeedRead
        client: root.client
        name: "settings.listeningSpeed"
    }

    ClientActions { id: changing; client: root.client }

    PodcastCorrections {
        id: podcastCorrections
        client: root.client
        auth: root.auth
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!root.selfNavigating) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !showRead.loading && !episodesRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            DesktopPageHeader {
                id: header
                width: parent.width
                visible: showRead.value !== null
                backVisible: true
                artworkIcon: "podcasts"
                artworkSource: String(root.podcast.coverUrl || "")
                artworkWhole: true
                title: String(root.podcast.title || "")
                subtitle: [root.podcast.author, root.podcast.episodesText].filter(part => part).join(" · ")
                onBackRequested: root.goBack()

                DesktopButton {
                    id: detailsButton
                    objectName: "showDetails"
                    text: "Details"
                    size: "sm"
                    variant: "ghost"
                    onClicked: DesktopSelection.select("podcastShow", root.showId)
                }
            }

            Flow {
                width: parent.width
                visible: showRead.value !== null
                spacing: 8

                DesktopTextField {
                    id: searchField
                    objectName: "showSearch"
                    width: 240
                    placeholderText: "Words of a title"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "showSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }

                DesktopComboBox {
                    id: orderBox
                    objectName: "showOrder"
                    accessibleName: "Order"
                    width: 160
                    enabled: !changing.busy
                    options: [{ value: "newest", label: "Newest first" }, { value: "oldest", label: "Oldest first" }]
                    value: root.choice.oldestFirst ? "oldest" : "newest"
                    // Another order begins at its first page.
                    onOptionSelected: value => root.change("podcasts.setOrder", { oldestFirst: value === "oldest" }, () => root.show(1))
                }

                PodcastShowSpeed {
                    id: speed
                    speed: root.chosenSpeed === undefined ? root.choice.speed : root.chosenSpeed
                    defaultSpeed: defaultSpeedRead.value ? defaultSpeedRead.value.speed : 1
                    onChosen: speed => {
                        root.chosenSpeed = speed;
                        root.change("podcasts.setSpeed", { speed: speed });
                    }
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: showRead.loading || episodesRead.loading
                errorTitle: showRead.notFound ? "No longer there" : "Something went wrong"
                errorMessage: showRead.errorMessage || episodesRead.errorMessage
                retryText: showRead.notFound ? "" : "Try again"
                empty: episodesRead.empty
                emptyTitle: root.queryText.length > 0 ? "No episode found" : "This show has no episodes"
                emptyDescription: root.queryText.length > 0 ? "No episode of this show has these words in its title." : ""
                loadingText: "Loading episodes…"
                onRetryRequested: {
                    if (showRead.errorMessage.length > 0) showRead.retry();
                    if (episodesRead.errorMessage.length > 0) episodesRead.retry();
                }
            }

            DesktopTextLink {
                objectName: "showGoneLink"
                visible: showRead.notFound
                text: "All shows"
                onClicked: root.router.navigate(PodcastRoutes.shows)
            }

            Repeater {
                id: seasons
                model: DesktopRowModel {
                    items: stateView.active ? [] : episodesRead.rows
                    keyField: "key"
                }

                delegate: Column {
                    id: season
                    readonly property var group: JSON.parse(model.json)
                    readonly property alias list: list
                    // Without a parent on its way out.
                    width: parent ? parent.width : 0
                    spacing: 12

                    DesktopText {
                        visible: text.length > 0
                        text: season.group.label
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                    }

                    PodcastEpisodeList {
                        id: list
                        episodes: season.group.episodes
                        client: root.client
                        controller: root.controller
                        router: root.router
                        corrections: podcastCorrections
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: episodesRead
                label: "Pages of episodes"
                onPageRequested: page => root.show(page)
            }
        }
    }
}
