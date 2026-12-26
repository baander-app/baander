import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The albums or artists of the library with a search, a genre filter and an order, as cards or as a list. The filters
 * and the page number are part of the route; this device keeps the choice of cards or list for the account.
 */
FocusScope {
    id: page
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: ""
    property string title: ""
    property string subtitle: ""
    property bool selfNavigating: false

    /** `album` or `artist`. */
    required property string kind
    /** `[{ label, value, sort, order }]`: the choices, and what they ask of the server. The first is the default. */
    required property var sortOptions

    readonly property string plural: page.kind + "s"
    readonly property string path: "/music/" + page.plural
    /** Starts the object names of the controls. */
    readonly property string prefix: page.kind === "album" ? "musicAlbums" : "musicArtists"

    property string searchText: ""
    property string selectedGenre: ""
    property string sortKey: page.sortOptions[0].value
    property string viewMode: String(views.recall(page.plural + "View", "grid")) === "list" ? "list" : "grid"

    readonly property bool filtered: page.searchText.length > 0 || page.selectedGenre.length > 0
    readonly property var genreOptions: {
        const genres = genresRead.rows
            .map(genre => ({ label: String(genre.name || genre.slug || ""), value: String(genre.slug || genre.name || "") }))
            .filter(genre => genre.value.length > 0)
            .sort((a, b) => a.label.localeCompare(b.label));
        if (page.selectedGenre.length > 0 && !genres.some(genre => genre.value === page.selectedGenre)) {
            genres.push({ label: page.selectedGenre, value: page.selectedGenre });
        }
        return [{ label: "All genres", value: "" }].concat(genres);
    }

    readonly property alias read: itemsRead
    readonly property alias rows: itemsRead.rows
    readonly property alias queryField: queryField
    readonly property alias searchButton: searchButton
    readonly property alias sortCombo: sortCombo
    readonly property alias genreCombo: genreCombo
    readonly property alias viewButton: viewButton
    readonly property alias prevButton: prevButton
    readonly property alias nextButton: nextButton
    readonly property alias pageLabel: pageLabel
    readonly property alias stateView: stateView
    readonly property alias cards: cards
    readonly property alias list: list

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (stateView.visible) stateView.focusInitial();
        else page.forceActiveFocus();
    }

    function load() {
        const query = page.router && page.router.query ? page.router.query : {};
        page.searchText = String(query.q || "");
        page.selectedGenre = String(query.genre || "");
        page.sortKey = page.sortOptions.some(option => option.value === query.sort) ? query.sort : page.sortOptions[0].value;
        queryField.text = page.searchText;
        itemsRead.page = fill.open(Math.max(1, Math.floor(Number(query.page)) || 1));
    }

    /** Shows page `number` of the current choices and puts them into the route. */
    function show(number) {
        itemsRead.page = number;
        const query = [["q", page.searchText], ["genre", page.selectedGenre],
                       ["sort", page.sortKey === page.sortOptions[0].value ? "" : page.sortKey],
                       ["page", number > 1 ? String(number) : ""]]
            .filter(entry => entry[1].length > 0)
            .map(entry => entry[0] + "=" + encodeURIComponent(entry[1])).join("&");
        page.selfNavigating = true;
        try {
            if (page.router) page.router.navigate(page.path + (query.length > 0 ? "?" + query : ""));
        } finally {
            page.selfNavigating = false;
        }
    }

    function applySearch() {
        page.searchText = queryField.text.trim();
        page.show(1);
    }

    function selectGenre(slug) {
        page.selectedGenre = slug;
        page.show(1);
    }

    function selectSort(value) {
        page.sortKey = value;
        page.show(1);
    }

    function toggleView() {
        page.viewMode = page.viewMode === "grid" ? "list" : "grid";
        views.remember(page.plural + "View", page.viewMode);
    }

    Component.onCompleted: page.load()

    Connections {
        target: page.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!page.selfNavigating) page.load(); }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) { if (kind === page.kind) itemsRead.refresh(); }
    }

    DesktopViewMemory {
        id: views
        auth: page.auth
    }

    ClientRead {
        id: genresRead
        client: page.client
        name: "library.genres"
    }

    ClientRead {
        id: itemsRead
        client: page.client
        name: "library." + page.plural
        parameters: {
            const sort = page.sortOptions.find(option => option.value === page.sortKey);
            return Object.assign({ limit: fill.limit, sort: sort.sort, order: sort.order },
                page.searchText.length > 0 ? { q: page.searchText } : {},
                page.selectedGenre.length > 0 ? { genre: page.selectedGenre } : {});
        }
    }

    DesktopPageFill {
        id: fill
        read: itemsRead
        area: page
        router: page.router
        cellHeight: 200
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageHeader {
        id: header
        x: 24
        y: 24
        width: parent.width - 48
        title: page.title
        subtitle: page.subtitle

        DesktopTextField {
            id: queryField
            objectName: page.prefix + "Search"
            width: 190
            placeholderText: "Search " + page.plural + "…"
            onAccepted: page.applySearch()
        }

        DesktopButton {
            id: searchButton
            objectName: page.prefix + "SearchButton"
            text: "Search"
            iconName: "search"
            variant: "secondary"
            onClicked: page.applySearch()
        }

        DesktopComboBox {
            id: sortCombo
            objectName: page.prefix + "Sort"
            accessibleName: "Sort by"
            width: 140
            options: page.sortOptions
            value: page.sortKey
            onOptionSelected: value => page.selectSort(value)
        }

        DesktopComboBox {
            id: genreCombo
            objectName: page.prefix + "Genre"
            accessibleName: "Genre"
            width: 140
            options: page.genreOptions
            value: page.selectedGenre
            onOptionSelected: value => page.selectGenre(value)
        }

        DesktopButton {
            id: viewButton
            objectName: page.prefix + "ViewToggle"
            text: page.viewMode === "grid" ? "List" : "Grid"
            iconName: page.viewMode === "grid" ? "list" : "grid"
            variant: "ghost"
            onClicked: page.toggleView()
        }
    }

    Item {
        id: body
        anchors.top: header.bottom
        anchors.topMargin: 16
        anchors.bottom: parent.bottom
        x: 24
        width: parent.width - 48

        MusicReadState {
            id: stateView
            anchors.fill: parent
            read: itemsRead
            loadingText: "Loading " + page.plural + "…"
            emptyTitle: page.filtered ? "No " + page.plural + " found" : "No " + page.plural + " yet"
            emptyDescription: page.filtered ? "Try another search or filter." : "Add your music library to get started."
        }

        DesktopPageScrollArea {
            anchors.fill: parent
            bleed: 8
            visible: !stateView.visible
            router: page.router
            ready: !itemsRead.loading

            Column {
                width: parent.width
                spacing: 16
                topPadding: 6
                bottomPadding: 24

                Flow {
                    objectName: page.prefix + "Flow"
                    visible: page.viewMode === "grid"
                    width: parent.width
                    spacing: 16

                    ArrowGroup {}

                    Repeater {
                        id: cards
                        model: DesktopRowModel { items: page.viewMode === "grid" ? itemsRead.rows : [] }

                        delegate: MusicCatalogCard {
                            objectName: page.prefix + "Card-" + index
                            kind: page.kind
                            item: JSON.parse(model.json)
                            client: page.client
                            controller: page.controller
                            router: page.router
                            auth: page.auth
                        }
                    }
                }

                Column {
                    id: listColumn
                    objectName: page.prefix + "List"
                    visible: page.viewMode === "list"
                    width: parent.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        id: list
                        model: DesktopRowModel { items: page.viewMode === "list" ? itemsRead.rows : [] }

                        delegate: MusicCatalogRow {
                            objectName: page.prefix + "Row-" + index
                            width: listColumn.width
                            kind: page.kind
                            item: JSON.parse(model.json)
                            trailingText: String(item.year || "")
                            client: page.client
                            controller: page.controller
                            router: page.router
                            auth: page.auth
                        }
                    }
                }

                Row {
                    visible: itemsRead.pages > 1
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: 8

                    DesktopButton {
                        id: prevButton
                        objectName: page.prefix + "Prev"
                        text: "Previous"
                        iconName: "chevron-left"
                        size: "sm"
                        variant: "ghost"
                        enabled: itemsRead.page > 1
                        onClicked: page.show(itemsRead.page - 1)
                    }

                    DesktopText {
                        id: pageLabel
                        anchors.verticalCenter: parent.verticalCenter
                        text: itemsRead.page + " / " + itemsRead.pages
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopButton {
                        id: nextButton
                        objectName: page.prefix + "Next"
                        text: "Next"
                        iconName: "chevron-right"
                        size: "sm"
                        variant: "ghost"
                        enabled: itemsRead.page < itemsRead.pages
                        onClicked: page.show(itemsRead.page + 1)
                    }
                }
            }
        }
    }
}
