import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie library browser: search, genre, release year and watched filters, sorting, grid/list
 * view toggle and page metadata from `GET /api/movies/`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.browse"
    property bool selfNavigating: false
    property string title: "All Movies"

    property var movies: []
    property var meta: ({})
    property bool loading: false
    property string errorMessage: ""
    property var genres: []
    property bool genresLoading: false
    property string genresError: ""

    property string queryText: ""
    property string selectedGenre: ""
    property string yearText: ""
    property string watched: "all"
    property string sort: "title_asc"
    property string viewMode: "grid"
    property int page: 1

    readonly property bool hasFilters: root.queryText.length > 0 || root.selectedGenre.length > 0
        || root.yearText.length > 0 || root.watched !== "all"
    readonly property int totalPages: Math.max(1, Number(root.meta && root.meta.last_page) || 1)
    readonly property int currentPage: Number(root.meta && root.meta.current_page) || root.page
    readonly property var genreOptions: root.buildGenreOptions()
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && root.movies.length === 0
    readonly property string emptyText: root.hasFilters ? "No movies match these filters."
        : "Your movie library is empty."

    readonly property alias stateView: stateViewItem
    readonly property alias searchField: searchFieldItem
    readonly property alias genreCombo: genreComboItem
    readonly property alias yearField: yearFieldItem
    readonly property alias watchedCombo: watchedComboItem
    readonly property alias sortCombo: sortComboItem
    readonly property alias gridRepeater: gridRepeaterItem
    readonly property alias listRepeater: listRepeaterItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias addDialog: addDialogItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function validSort(value) {
        const allowed = ["title_asc", "title_desc", "year_desc", "year_asc", "rating_desc", "added_desc"];
        return allowed.indexOf(value) >= 0 ? value : "title_asc";
    }

    function positiveInt(value, fallback) {
        const number = Number(value);
        return isFinite(number) && number > 0 && Math.floor(number) === number ? number : fallback;
    }

    function readQuery() {
        root.queryText = root.queryParam("q", "");
        root.selectedGenre = root.queryParam("genre", "");
        root.yearText = root.queryParam("year", "");
        const watchedValue = root.queryParam("watched", "all");
        root.watched = watchedValue === "watched" || watchedValue === "unwatched" ? watchedValue : "all";
        root.sort = root.validSort(root.queryParam("sort", "title_asc"));
        root.viewMode = root.queryParam("view", "grid") === "list" ? "list" : "grid";
        root.page = root.positiveInt(root.queryParam("page", "1"), 1);
        if (root.searchField) root.searchField.text = root.queryText;
        if (root.yearField) root.yearField.text = root.yearText;
    }

    function buildPath(targetPage) {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.selectedGenre.length > 0) parts.push("genre=" + root.encode(root.selectedGenre));
        if (root.yearText.length > 0) parts.push("year=" + root.encode(root.yearText));
        if (root.watched !== "all") parts.push("watched=" + root.encode(root.watched));
        if (root.sort !== "title_asc") parts.push("sort=" + root.encode(root.sort));
        if (root.viewMode === "list") parts.push("view=list");
        const pageNumber = targetPage !== undefined ? targetPage : root.page;
        if (pageNumber > 1) parts.push("page=" + pageNumber);
        return "/movies/browse" + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function reload() {
        root.readQuery();
        root.loadMovies();
        if (root.genres.length === 0 && !root.genresLoading) root.loadGenres();
    }

    function load() { root.reload(); }

    function loadMovies() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.loading = false;
            root.errorMessage = "";
            return;
        }
        root.loading = true;
        root.errorMessage = "";
        const query = {
            page: root.page,
            limit: 24,
            watched: root.watched,
            sort: root.sort
        };
        if (root.queryText.length > 0) query.q = root.queryText;
        if (root.selectedGenre.length > 0) query.genre = root.selectedGenre;
        const yearNumber = Number(root.yearText);
        if (root.yearText.length > 0 && isFinite(yearNumber) && yearNumber > 0) query.year = Math.floor(yearNumber);
        const requestedPage = root.page;
        root.api.getWithQuery("/api/movies/", query, function(response) {
            if (root.page !== requestedPage) return;
            root.loading = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Could not load movies. Try again.";
                root.movies = [];
                root.meta = {};
                return;
            }
            const body = response.data || {};
            root.movies = Array.isArray(body.data) ? body.data : [];
            root.meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            if (root.meta.current_page !== undefined) root.page = root.positiveInt(root.meta.current_page, root.page);
            root.errorMessage = "";
        });
    }

    function loadGenres() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.genresLoading = false;
            root.genresError = "";
            return;
        }
        root.genresLoading = true;
        root.genresError = "";
        root.fetchGenrePage(1, []);
    }

    function fetchGenrePage(pageNumber, collected) {
        root.api.getWithQuery("/api/movies/genres", { page: pageNumber, limit: 100 }, function(response) {
            if (!response || response.ok !== true) {
                root.genresLoading = false;
                root.genresError = response && response.error ? String(response.error)
                    : "Could not load genre filters.";
                root.genres = collected;
                return;
            }
            const body = response.data || {};
            const list = Array.isArray(body.data) ? body.data : [];
            const merged = collected.concat(list);
            const meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            const last = Number(meta.last_page) || 1;
            if (pageNumber < last && pageNumber < 20) {
                root.fetchGenrePage(pageNumber + 1, merged);
                return;
            }
            root.genres = merged;
            root.genresLoading = false;
        });
    }

    function buildGenreOptions() {
        const options = [{ label: "All genres", value: "" }];
        for (let i = 0; i < root.genres.length; ++i) {
            const genre = root.genres[i];
            if (!genre) continue;
            options.push({ label: String(genre.name || genre.slug || "Genre"), value: String(genre.slug || "") });
        }
        let known = false;
        for (let i = 0; i < root.genres.length; ++i) {
            if (root.genres[i] && String(root.genres[i].slug) === root.selectedGenre) {
                known = true;
                break;
            }
        }
        if (root.selectedGenre.length > 0 && !known) {
            options.push({ label: root.selectedGenre, value: root.selectedGenre });
        }
        return options;
    }

    function applyFilters() {
        root.queryText = root.searchField.text.trim();
        root.yearText = root.yearField.text.trim();
        root.page = 1;
        root.navigate(root.buildPath(1));
        root.loadMovies();
    }

    function clearFilters() {
        root.queryText = "";
        root.selectedGenre = "";
        root.yearText = "";
        root.watched = "all";
        root.page = 1;
        if (root.searchField) root.searchField.text = "";
        if (root.yearField) root.yearField.text = "";
        root.navigate(root.buildPath(1));
        root.loadMovies();
    }

    function changeSort(value) {
        root.sort = root.validSort(String(value));
        root.page = 1;
        root.navigate(root.buildPath(1));
        root.loadMovies();
    }

    function toggleView() {
        root.viewMode = root.viewMode === "grid" ? "list" : "grid";
        root.navigate(root.buildPath(root.page));
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.page) return;
        root.page = target;
        root.navigate(root.buildPath(target));
        root.loadMovies();
    }

    function openMovie(movie) {
        if (!movie) return;
        root.navigate("/movies/" + root.encode(movie.publicId));
    }

    Component.onCompleted: root.reload()

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            if (root.selfNavigating) return;
            root.readQuery();
            root.loadMovies();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            Item {
                id: browseHeader
                objectName: "moviesBrowseHeader"
                width: parent.width
                readonly property real actionSpacing: 10
                readonly property real actionsNaturalWidth: browseBackButton.implicitWidth
                    + sortComboItem.width + browseViewToggle.implicitWidth + actionSpacing * 2
                readonly property bool inlineActions: width >= actionsNaturalWidth + 12 + browseTitleText.implicitWidth + 12
                height: inlineActions ? Math.max(titleRow.height, actionsFlow.height)
                    : titleRow.height + 10 + actionsFlow.height

                RowLayout {
                    id: titleRow
                    width: browseHeader.inlineActions
                        ? Math.max(120, browseHeader.width - browseHeader.actionsNaturalWidth - 12)
                        : browseHeader.width
                    spacing: 10

                    DesktopText {
                        id: browseTitleText
                        objectName: "moviesBrowseTitle"
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignVCenter
                        text: "All Movies"
                        typeRole: DesktopTheme.text.hero
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }
                }

                Flow {
                    id: actionsFlow
                    x: browseHeader.inlineActions ? browseHeader.width - actionsFlow.width : 0
                    y: browseHeader.inlineActions ? 0 : titleRow.height + 10
                    width: browseHeader.inlineActions ? browseHeader.actionsNaturalWidth : browseHeader.width
                    spacing: browseHeader.actionSpacing

                    DesktopButton {
                        id: browseBackButton
                        objectName: "moviesBrowseBack"
                        text: "Movies home"
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.navigate("/movies")
                    }

                    DesktopComboBox {
                        id: sortComboItem
                        objectName: "moviesSortCombo"
                        width: 190
                        height: 34
                        options: [
                            { label: "Title (A–Z)", value: "title_asc" },
                            { label: "Title (Z–A)", value: "title_desc" },
                            { label: "Newest releases", value: "year_desc" },
                            { label: "Oldest releases", value: "year_asc" },
                            { label: "Highest rated", value: "rating_desc" },
                            { label: "Recently added", value: "added_desc" }
                        ]
                        value: root.sort
                        onOptionSelected: function(value) { root.changeSort(value); }
                    }

                    DesktopButton {
                        id: browseViewToggle
                        objectName: "moviesViewToggle"
                        text: root.viewMode === "grid" ? "List view" : "Grid view"
                        iconName: root.viewMode === "grid" ? "queue" : "browse"
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.toggleView()
                    }
                }
            }

            Flow {
                width: parent.width
                spacing: 10

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "moviesSearchField"
                    width: 280
                    label: "Search movies"
                    placeholderText: "Find a title"
                    onAccepted: root.applyFilters()
                }

                DesktopComboBox {
                    id: genreComboItem
                    objectName: "moviesGenreCombo"
                    width: 200
                    label: "Genre"
                    options: root.genreOptions
                    value: root.selectedGenre
                    onOptionSelected: function(value) { root.selectedGenre = value; }
                }

                DesktopTextField {
                    id: yearFieldItem
                    objectName: "moviesYearField"
                    width: 120
                    label: "Release year"
                    placeholderText: "Any year"
                    onAccepted: root.applyFilters()
                }

                DesktopComboBox {
                    id: watchedComboItem
                    objectName: "moviesWatchedCombo"
                    width: 150
                    label: "Watched"
                    options: [
                        { label: "All movies", value: "all" },
                        { label: "Watched", value: "watched" },
                        { label: "Unwatched", value: "unwatched" }
                    ]
                    value: root.watched
                    onOptionSelected: function(value) { root.watched = value; }
                }

                DesktopButton {
                    objectName: "moviesApplyFilters"
                    text: "Apply"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.applyFilters()
                }

                DesktopButton {
                    objectName: "moviesClearFilters"
                    visible: root.hasFilters
                    text: "Clear filters"
                    variant: "ghost"
                    size: "sm"
                    onClicked: root.clearFilters()
                }
            }

            RowLayout {
                width: parent.width
                spacing: 8
                visible: root.genresError.length > 0

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: "Could not load genre filters. " + root.genresError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopButton {
                    objectName: "moviesRetryGenres"
                    Layout.alignment: Qt.AlignVCenter
                    text: "Retry genres"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.loadGenres()
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "No movies"
                emptyDescription: root.emptyText
                loadingText: "Loading movies…"
                onRetryRequested: root.loadMovies()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0 && root.viewMode === "grid"

                Repeater {
                    id: gridRepeaterItem
                    model: root.movies
                    delegate: DesktopMovieCard {
                        movie: modelData
                        api: root.api
                        controller: root.controller
                        router: root.router
                        onChanged: root.loadMovies()
                        onAddToCollectionRequested: function(movie) {
                            addDialog.openFor(movie.publicId, movie.title);
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 2
                visible: !root.loading && root.errorMessage.length === 0 && root.viewMode === "list"

                Repeater {
                    id: listRepeaterItem
                    model: root.movies
                    delegate: DesktopListRow {
                        width: parent.width
                        height: 56
                        title: modelData && modelData.title ? String(modelData.title) : "Untitled"
                        subtitle: root.movieSubtitle(modelData)
                        iconName: "movies"
                        trailingText: modelData && modelData.progress ? "In progress" : ""
                        onClicked: root.openMovie(modelData)
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                visible: root.totalPages > 1 && !root.loading && root.errorMessage.length === 0

                DesktopButton {
                    id: previousButtonItem
                    objectName: "moviesPreviousPage"
                    text: "Previous"
                    variant: "outline"
                    size: "sm"
                    enabled: root.currentPage > 1
                    onClicked: root.setPage(root.currentPage - 1)
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.currentPage + " / " + root.totalPages
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: nextButtonItem
                    objectName: "moviesNextPage"
                    text: "Next"
                    variant: "outline"
                    size: "sm"
                    enabled: root.currentPage < root.totalPages
                    onClicked: root.setPage(root.currentPage + 1)
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }

    function movieSubtitle(movie) {
        if (!movie) return "";
        const parts = [];
        if (movie.year !== undefined && movie.year !== null) parts.push(String(movie.year));
        if (typeof movie.rating === "number") parts.push(movie.rating.toFixed(1));
        return parts.join(" · ");
    }
}
