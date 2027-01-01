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
    /** Whether the member gets messages, as they chose it, until the server's answer has it. */
    property var chosenMessages: undefined

    readonly property string showId: String(root.params.publicId || "")
    readonly property var podcast: showRead.value || ({})
    readonly property var choice: root.podcast.choice || ({ oldestFirst: false, speed: null, notify: false })
    readonly property bool notifies: root.chosenMessages === undefined ? root.choice.notify === true : root.chosenMessages
    /** No change is on its way, and the show was read after the last one. */
    readonly property bool settled: !changing.busy && !showRead.refreshing && !showRead.outdated
    readonly property string title: root.podcast.title || "Podcast"

    readonly property alias showRead: showRead
    readonly property alias episodes: episodesRead
    readonly property alias header: header
    readonly property alias detailsButton: detailsButton
    readonly property alias menuButton: menuButton
    readonly property alias menu: menu
    readonly property alias unansweredText: unansweredText
    readonly property alias ending: ending
    readonly property alias searchField: searchField
    readonly property alias orderBox: orderBox
    readonly property alias speed: speed
    readonly property alias messagesSwitch: messagesSwitch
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
            // While the show cannot be read again, nothing settles.
            if (!changing.busy && !showRead.refreshing) root.showSaved();
            DesktopToasts.refused(answer);
        });
    }

    /** Shows what the server has in place of what was chosen. */
    function showSaved() {
        root.chosenSpeed = undefined;
        root.chosenMessages = undefined;
    }

    onSettledChanged: if (root.settled) root.showSaved()

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: showRead
        client: root.client
        name: root.showId.length > 0 ? "podcasts.show" : ""
        parameters: ({ showId: root.showId, administrator: root.auth !== null && root.auth.isAdmin === true, dates: SystemDates.words, utcOffset: SystemDates.utcOffset() })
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

    PodcastSubscriptionEnd {
        id: ending
        client: root.client
        // The page of the show is gone with it.
        onEnded: root.router.replace(PodcastRoutes.home)
    }

    DesktopMenu {
        id: menu
        objectName: "podcastShowPageMenu"
        accessibleName: root.title
        model: {
            const corrections = podcastCorrections.offered ? podcastCorrections.showChoices : [];
            const end = root.podcast.mayEnd === true ? [{ id: "end", label: "End subscription", danger: true }] : [];
            return corrections.concat(corrections.length > 0 && end.length > 0 ? [{ separator: true }] : [], end);
        }
        onTriggered: id => {
            if (id === "end") ending.start(root.podcast);
            else podcastCorrections.start(id, root.podcast);
        }
    }

    function openMenu(source, x, y) {
        const at = root.mapFromItem(source, x, y);
        if (menu.itemCount > 0) menu.showAt(at.x, at.y);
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
                onMenuRequested: (x, y) => root.openMenu(header, x, y)

                DesktopButton {
                    id: detailsButton
                    objectName: "showDetails"
                    text: "Details"
                    size: "sm"
                    variant: "ghost"
                    onClicked: DesktopSelection.select("podcastShow", root.showId)
                }

                DesktopButton {
                    id: menuButton
                    objectName: "showMenu"
                    visible: menu.itemCount > 0
                    text: "More"
                    size: "sm"
                    variant: "ghost"
                    Accessible.expandable: true
                    Accessible.expanded: menu.opened
                    onClicked: root.openMenu(menuButton, 0, menuButton.height + 4)
                }
            }

            DesktopText {
                id: unansweredText
                objectName: "showUnanswered"
                width: parent.width
                visible: text.length > 0
                text: String(root.podcast.unansweredText || "")
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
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

                DesktopSwitch {
                    id: messagesSwitch
                    objectName: "showMessages"
                    width: Math.min(implicitWidth, parent.width)
                    height: speed.height
                    text: "Tell me about new episodes"
                    checked: root.notifies
                    onToggled: notify => {
                        root.chosenMessages = notify;
                        // The press has ended the binding.
                        messagesSwitch.checked = Qt.binding(() => root.notifies);
                        root.change("podcasts.setMessages", { notify: notify });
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
