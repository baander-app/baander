import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The member's favorite songs, albums and artists, one tab each. The tab and the page number are part of the route. */
FocusScope {
    id: page
    objectName: "musicFavoritesPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.favorites"
    property string title: "Favorites"
    property string subtitle: "Loved songs, albums and artists."

    property string tab: "songs"
    property string actionError: ""
    property string statusMessage: ""
    property alias pageNumber: favoritesRead.page
    readonly property int limit: 48
    readonly property alias lastPage: favoritesRead.pages
    readonly property alias total: favoritesRead.total
    readonly property alias errorMessage: favoritesRead.errorMessage
    readonly property alias unloveBusy: actions.busy
    readonly property string state: favoritesRead.loading ? "loading"
        : (page.errorMessage.length > 0 ? "error" : (favoritesRead.rows.length === 0 ? "empty" : "ready"))
    /** Those of another tab are of another kind, so they do not stay while this one is read. */
    readonly property var items: page.state === "ready" ? favoritesRead.rows : []
    property bool selfNavigating: false

    readonly property var tabModel: [
        { key: "songs", label: "Songs", icon: "songs" },
        { key: "albums", label: "Albums", icon: "albums" },
        { key: "artists", label: "Artists", icon: "artists" }
    ]

    readonly property alias read: favoritesRead
    readonly property alias player: player
    readonly property alias tabs: tabs
    readonly property alias stateView: stateView
    readonly property alias songRows: songRows
    readonly property alias cards: cards
    readonly property alias prevButton: prevButton
    readonly property alias nextButton: nextButton
    readonly property alias pageLabel: pageLabel
    readonly property alias actionErrorText: actionErrorText
    readonly property alias statusText: statusText
    readonly property alias addDialog: addDialog

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        if (page.state === "ready") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    /** Takes the tab and the page number from the route. */
    function open() {
        const query = page.router && page.router.query ? page.router.query : {};
        page.tab = page.tabModel.some(tab => tab.key === query.tab) ? query.tab : "songs";
        page.pageNumber = Math.max(1, Math.trunc(Number(query.page)) || 1);
        page.actionError = "";
    }

    /** Shows a page of a tab and puts both into the route. */
    function show(tab, number) {
        page.tab = tab;
        page.pageNumber = number;
        page.actionError = "";
        page.statusMessage = "";
        page.selfNavigating = true;
        try {
            page.navigate("/music/favorites?tab=" + tab + (number > 1 ? "&page=" + number : ""));
        } finally {
            page.selfNavigating = false;
        }
    }

    function selectTab(key) {
        if (page.tab !== key) page.show(key, 1);
    }

    function changePage(delta) {
        const next = Math.max(1, Math.min(page.lastPage, page.pageNumber + delta));
        if (next !== page.pageNumber) page.show(page.tab, next);
    }

    function playSong(index) {
        page.actionError = "";
        player.play({ kind: "songs", songs: page.items, index: index, sourceId: "favorites", name: "Favorite songs" },
            error => page.actionError = error);
    }

    function openSongDetails(index) {
        const song = page.items[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function openAddDialog(index) {
        const song = page.items[index];
        if (!song || !song.publicId) return;
        addDialog.openFor(String(song.publicId), String(song.title || ""));
    }

    /** `kind` is `song`, `album` or `artist`. */
    function unlove(kind, publicId) {
        if (page.unloveBusy || !publicId) return;
        page.actionError = "";
        page.statusMessage = "";
        actions.call("favorites.set", { kind: kind, publicId: publicId, favorite: false }, answer => {
            if (answer.ok) page.statusMessage = answer.value.message;
            else page.actionError = answer.error;
        });
    }

    Component.onCompleted: page.open()

    Connections {
        target: page.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!page.selfNavigating) page.open(); }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) { if (kind + "s" === page.tab) favoritesRead.refresh(); }
    }

    ClientRead {
        id: favoritesRead
        client: page.client
        name: "favorites." + page.tab
        parameters: ({ limit: page.limit })
    }

    ClientActions {
        id: actions
        client: page.client
    }

    MusicPlayer {
        id: player
        client: page.client
        controller: page.controller
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        client: page.client
        auth: page.auth
        onAdded: function(playlistPublicId, playlistName) {
            page.statusMessage = "Added to " + playlistName + ".";
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle
        }

        DesktopTabs {
            id: tabs
            objectName: "musicFavoritesTabs"
            model: page.tabModel
            currentKey: page.tab
            onTabSelected: function(key) { page.selectTab(key); }
        }

        DesktopText {
            id: actionErrorText
            objectName: "musicFavoritesError"
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            id: statusText
            objectName: "musicFavoritesStatus"
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 100)

            MusicStatePanel {
                id: stateView
                anchors.fill: parent
                visible: page.state !== "ready"
                state: page.state
                errorMessage: page.errorMessage
                loadingText: "Loading favorite " + page.tab + "…"
                emptyTitle: page.emptyTitle()
                emptyDescription: ({
                    songs: "Favorite a song from its menu to find it here.",
                    albums: "Favorite an album from its menu or page to find it here.",
                    artists: "Favorite an artist from its menu or page to find it here."
                })[page.tab]
                onRetryRequested: favoritesRead.retry()
            }

            DesktopPageScrollArea {
                anchors.fill: parent
                visible: page.state === "ready"
                router: page.router
                ready: page.state !== "loading"

                Column {
                    width: parent.width
                    spacing: 14
                    topPadding: 6
                    bottomPadding: 12

                    Column {
                        id: songColumn
                        objectName: "musicFavoritesSongs"
                        visible: page.tab === "songs"
                        width: parent.width
                        spacing: 2

                        Repeater {
                            id: songRows
                            model: DesktopRowModel { items: page.tab === "songs" ? page.items : [] }

                            delegate: MusicTrackRow {
                                readonly property var song: JSON.parse(model.json)
                                objectName: "musicFavoriteSong-" + index
                                width: songColumn.width
                                selects: true
                                songData: song
                                client: page.client
                                api: page.api
                                controller: page.controller
                                router: page.router
                                auth: page.auth
                                numberText: String((page.pageNumber - 1) * page.limit + index + 1)
                                title: String(song.title || "Unknown")
                                subtitle: [song.artistName, song.albumName].filter(part => part).join(" · ")
                                durationText: song.lengthText
                                available: song.available !== false
                                badgeText: song.available === false ? "Unavailable" : ""
                                loved: true
                                showLove: true
                                showAdd: true
                                showDetails: true
                                onActivated: page.playSong(index)
                                onLovedToggled: page.unlove("song", song.publicId)
                                onAddRequested: page.openAddDialog(index)
                                onDetailsRequested: page.openSongDetails(index)
                            }
                        }
                    }

                    Flow {
                        objectName: "musicFavoritesItems"
                        visible: page.tab !== "songs"
                        width: parent.width
                        spacing: 16

                        Repeater {
                            id: cards
                            model: DesktopRowModel { items: page.tab === "songs" ? [] : page.items }

                            delegate: Column {
                                id: favorite
                                readonly property var item: JSON.parse(model.json)
                                readonly property alias card: card
                                width: 168
                                spacing: 4

                                MusicCatalogCard {
                                    id: card
                                    objectName: page.tab + "FavoriteCard-" + index
                                    kind: page.tab === "artists" ? "artist" : "album"
                                    item: favorite.item
                                    client: page.client
                                    api: page.api
                                    controller: page.controller
                                    router: page.router
                                    auth: page.auth
                                }

                                DesktopButton {
                                    objectName: page.tab + "FavoriteUnlove-" + index
                                    width: parent.width
                                    text: "Unfavorite"
                                    iconName: "star"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: !page.unloveBusy
                                    onClicked: page.unlove(card.kind, favorite.item.publicId)
                                }
                            }
                        }
                    }
                }
            }
        }

        Row {
            visible: page.state === "ready" && page.lastPage > 1
            anchors.horizontalCenter: parent.horizontalCenter
            spacing: 8

            DesktopButton {
                id: prevButton
                objectName: "musicFavoritesPrev"
                text: "Previous"
                iconName: "chevron-left"
                size: "sm"
                variant: "ghost"
                enabled: page.pageNumber > 1
                onClicked: page.changePage(-1)
            }

            DesktopText {
                id: pageLabel
                anchors.verticalCenter: parent.verticalCenter
                text: page.pageNumber + " / " + page.lastPage
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                id: nextButton
                objectName: "musicFavoritesNext"
                text: "Next"
                iconName: "chevron-right"
                size: "sm"
                variant: "ghost"
                enabled: page.pageNumber < page.lastPage
                onClicked: page.changePage(1)
            }
        }
    }

    function emptyTitle() {
        if (page.tab === "albums") return "No favorite albums";
        if (page.tab === "artists") return "No favorite artists";
        return "No favorite songs";
    }
}
