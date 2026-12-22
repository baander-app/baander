import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicAlbumsPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.albums"
    property string title: "Albums"
    property string subtitle: "Browse albums in the music library."

    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property var albums: []
    property int pageNumber: 1
    property int lastPage: 1
    property int total: 0
    property int limit: 24
    property string sortKey: "name_asc"
    property string searchText: ""
    property string selectedGenre: ""
    property string selectedGenreLabel: "All genres"
    property string viewMode: "grid"
    property var genreOptions: [{ label: "All genres", value: "" }]
    property int generation: 0

    readonly property alias apiHelper: helper
    readonly property alias queryField: queryField
    readonly property alias searchButton: searchButton
    readonly property alias sortCombo: sortCombo
    readonly property alias genreCombo: genreCombo
    readonly property alias viewButton: viewButton
    readonly property alias prevButton: prevButton
    readonly property alias nextButton: nextButton
    readonly property alias pageLabel: pageLabel
    readonly property alias stateView: stateView
    readonly property alias albumsFlow: albumsFlow
    readonly property alias listColumn: listColumn

    readonly property var sortOptions: [
        { label: "Name A-Z", value: "name_asc" },
        { label: "Name Z-A", value: "name_desc" },
        { label: "Artist A-Z", value: "artist_asc" },
        { label: "Newest first", value: "year_desc" },
        { label: "Oldest first", value: "year_asc" }
    ]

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

    function sortPair(key) {
        switch (key) {
        case "name_desc": return { sort: "title", order: "desc" };
        case "artist_asc": return { sort: "artist", order: "asc" };
        case "year_desc": return { sort: "year", order: "desc" };
        case "year_asc": return { sort: "year", order: "asc" };
        default: return { sort: "title", order: "asc" };
        }
    }

    function artistNames(album) {
        const list = album && Array.isArray(album.artists) ? album.artists : [];
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        return names.join(", ");
    }

    function artworkOf(album) {
        const cover = album && album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }

    function subtitleOf(album) {
        const artists = page.artistNames(album);
        if (artists.length > 0) return artists;
        if (album && album.year) return String(album.year);
        return album && album.type ? String(album.type) : "";
    }

    function loadGenres() {
        helper.get("/api/genres/", null, function(response) {
            if (!helper.ok(response)) return;
            const raw = helper.arrayOf(helper.payload(response));
            const options = [{ label: "All genres", value: "" }];
            const genres = [];
            for (let i = 0; i < raw.length; ++i) {
                const genre = raw[i] || {};
                const slug = String(genre.slug || genre.name || "");
                if (slug.length === 0) continue;
                genres.push({ label: String(genre.name || slug), value: slug });
            }
            genres.sort(function(a, b) { return a.label.localeCompare(b.label); });
            for (let i = 0; i < genres.length; ++i) options.push(genres[i]);
            page.genreOptions = options;
            if (page.selectedGenre.length > 0) {
                for (let i = 0; i < genres.length; ++i) {
                    if (genres[i].value === page.selectedGenre) {
                        page.selectedGenreLabel = genres[i].label;
                        break;
                    }
                }
            }
        });
    }

    function loadAlbums() {
        const generation = ++page.generation;
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        const ordering = page.sortPair(page.sortKey);
        const query = {
            page: page.pageNumber,
            limit: page.limit,
            sort: ordering.sort,
            order: ordering.order
        };
        if (page.searchText.length > 0) query.q = page.searchText;
        if (page.selectedGenre.length > 0) query.genre = page.selectedGenre;
        helper.get("/api/albums/", query, function(response) {
            if (generation !== page.generation) return;
            if (!helper.ok(response)) {
                page.albums = [];
                page.errorMessage = helper.errorMessage(response, "Failed to load albums.");
                page.state = "error";
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const meta = helper.meta(response);
            page.albums = raw;
            page.pageNumber = meta.current_page !== undefined ? Number(meta.current_page) : page.pageNumber;
            page.lastPage = meta.last_page !== undefined ? Math.max(1, Number(meta.last_page)) : 1;
            page.total = meta.total !== undefined ? Number(meta.total) : raw.length;
            page.state = raw.length === 0 ? "empty" : "ready";
        });
    }

    function applySearch() {
        page.searchText = queryField.text.trim();
        page.pageNumber = 1;
        page.loadAlbums();
    }

    function changePage(delta) {
        const next = Math.max(1, Math.min(page.lastPage, page.pageNumber + delta));
        if (next === page.pageNumber) return;
        page.pageNumber = next;
        page.loadAlbums();
    }

    function selectGenre(value) {
        page.selectedGenre = String(value || "");
        for (let i = 0; i < page.genreOptions.length; ++i) {
            if (String(page.genreOptions[i].value) === page.selectedGenre) {
                page.selectedGenreLabel = String(page.genreOptions[i].label);
                break;
            }
        }
        page.pageNumber = 1;
        page.loadAlbums();
    }

    function selectSort(value) {
        page.sortKey = String(value || "name_asc");
        page.pageNumber = 1;
        page.loadAlbums();
    }

    function openAlbum(album) {
        if (!album || !album.publicId) return;
        page.navigate("/music/albums/" + encodeURIComponent(String(album.publicId)));
    }

    Component.onCompleted: {
        if (page.router && page.router.query) {
            if (page.router.query.genre) page.selectedGenre = String(page.router.query.genre);
            if (page.router.query.sort) page.sortKey = String(page.router.query.sort);
        }
        page.loadGenres();
        page.loadAlbums();
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "album") helper.updateSaved(page, "albums", item);
        }
    }

    MusicApi {
        id: helper
        api: page.api
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 14

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopTextField {
                id: queryField
                objectName: "musicAlbumsSearch"
                width: 190
                placeholderText: "Search albums..."
                text: page.searchText
                onAccepted: page.applySearch()
            }

            DesktopButton {
                id: searchButton
                objectName: "musicAlbumsSearchButton"
                text: "Search"
                iconName: "search"
                size: "sm"
                variant: "secondary"
                onClicked: page.applySearch()
            }

            DesktopComboBox {
                id: sortCombo
                objectName: "musicAlbumsSort"
                width: 140
                options: page.sortOptions
                value: page.sortKey
                onOptionSelected: function(value) { page.selectSort(value); }
            }

            DesktopComboBox {
                id: genreCombo
                objectName: "musicAlbumsGenre"
                width: 140
                options: page.genreOptions
                value: page.selectedGenre
                onOptionSelected: function(value) { page.selectGenre(value); }
            }

            DesktopButton {
                id: viewButton
                objectName: "musicAlbumsViewToggle"
                text: page.viewMode === "grid" ? "List" : "Grid"
                iconName: page.viewMode === "grid" ? "list" : "grid"
                size: "sm"
                variant: "ghost"
                onClicked: page.viewMode = page.viewMode === "grid" ? "list" : "grid"
            }
        }

        DesktopText {
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 48)

            MusicStatePanel {
                id: stateView
                anchors.fill: parent
                visible: page.state !== "ready"
                state: page.state === "empty" ? "empty" : (page.state === "error" ? "error" : "loading")
                errorMessage: page.errorMessage
                loadingText: "Loading albums..."
                emptyTitle: "No albums found"
                emptyDescription: "Try another search or filter."
                onRetryRequested: page.loadAlbums()
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: page.state === "ready"

                Column {
                    x: 0
                    width: Math.max(0, parent.width)
                    spacing: 16

                    Flow {
                        id: albumsFlow
                        objectName: "musicAlbumsFlow"
                        visible: page.viewMode === "grid"
                        width: parent.width
                        spacing: 16

                        Repeater {
                            model: page.albums

                            delegate: MusicCoverCard {
                                readonly property var album: modelData || ({})
                                objectName: "musicAlbumCard-" + index
                                width: 168
                                height: implicitHeight
                                contextKind: "album"
                                contextItem: album
                                api: page.api
                                controller: page.controller
                                router: page.router
                                auth: page.auth
                                title: String(album.title || "Untitled")
                                subtitle: page.subtitleOf(album)
                                artworkSource: page.artworkOf(album)
                                iconName: "albums"
                                onActivated: page.openAlbum(album)
                            }
                        }
                    }

                    Column {
                        id: listColumn
                        objectName: "musicAlbumsList"
                        visible: page.viewMode === "list"
                        width: parent.width
                        spacing: 4

                        Repeater {
                            model: page.albums

                            delegate: DesktopListRow {
                                readonly property var album: modelData || ({})
                                objectName: "musicAlbumRow-" + index
                                width: listColumn.width
                                title: String(album.title || "Untitled")
                                subtitle: page.subtitleOf(album)
                                iconName: "albums"
                                trailingText: album.year ? String(album.year) : ""
                                onClicked: page.openAlbum(album)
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
                objectName: "musicAlbumsPrev"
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
                objectName: "musicAlbumsNext"
                text: "Next"
                iconName: "chevron-right"
                size: "sm"
                variant: "ghost"
                enabled: page.pageNumber < page.lastPage
                onClicked: page.changePage(1)
            }
        }
    }
}
