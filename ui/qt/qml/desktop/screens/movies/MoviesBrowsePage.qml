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

    readonly property alias movies: moviesRead.rows
    readonly property alias loading: moviesRead.loading
    readonly property alias errorMessage: moviesRead.errorMessage
    property var genres: []
    property bool genresLoading: false
    property string genresError: ""
    property int genresGeneration: 0

    property string queryText: ""
    property string selectedGenre: ""
    property string yearText: ""
    property string watched: "all"
    property string sort: "title_asc"
    property string viewMode: "grid"
    property alias page: moviesRead.page
    /** The choices in the filter row, which count once they are applied. */
    property string genreDraft: ""
    property string watchedDraft: "all"

    readonly property bool hasFilters: root.queryText.length > 0 || root.selectedGenre.length > 0
        || root.yearText.length > 0 || root.watched !== "all"
    readonly property alias totalPages: moviesRead.lastPage
    readonly property alias currentPage: moviesRead.currentPage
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

    function validYear(value) {
        const year = root.positiveInt(value, 0);
        return year > 0 && year <= 9999 ? String(year) : "";
    }

    function readQuery() {
        root.queryText = root.queryParam("q", "");
        root.selectedGenre = root.queryParam("genre", "");
        root.yearText = root.validYear(root.queryParam("year", ""));
        const watchedValue = root.queryParam("watched", "all");
        root.watched = watchedValue === "watched" || watchedValue === "unwatched" ? watchedValue : "all";
        root.sort = root.validSort(root.queryParam("sort", "title_asc"));
        root.viewMode = root.queryParam("view", "grid") === "list" ? "list" : "grid";
        root.page = root.positiveInt(root.queryParam("page", "1"), 1);
        root.showApplied();
    }

    /** Puts the applied filters into the filter row. */
    function showApplied() {
        root.searchField.text = root.queryText;
        root.genreDraft = root.selectedGenre;
        root.yearField.text = root.yearText;
        root.watchedDraft = root.watched;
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
        const query = { watched: root.watched, sort: root.sort };
        if (root.queryText.length > 0) query.q = root.queryText;
        if (root.selectedGenre.length > 0) query.genre = root.selectedGenre;
        if (root.yearText.length > 0) query.year = Number(root.yearText);
        moviesRead.query = query;
        moviesRead.load();
    }

    function loadGenres() {
        root.genresLoading = true;
        root.genresError = "";
        root.fetchGenres(1, [], null);
    }

    /** Reads the filter's genres page by page; with `done`, a failed read keeps those it has. */
    function fetchGenres(pageNumber, collected, done) {
        const generation = pageNumber === 1 ? ++root.genresGeneration : root.genresGeneration;
        helper.get("/api/movies/genres", { page: pageNumber, limit: 100 }, function(response) {
            if (generation !== root.genresGeneration) {
                if (done) done(false);
                return;
            }
            const refused = genresReload.refused(response);
            if (!helper.ok(response)) {
                if (!done || refused || root.genresLoading) {
                    root.genres = collected;
                    root.genresError = helper.errorMessage(response, "Try again.");
                }
                root.genresLoading = false;
                if (done) done(refused);
                return;
            }
            const genres = collected.concat(helper.arrayOf(helper.payload(response)));
            if (pageNumber < Number(helper.meta(response).last_page) && pageNumber < 20) {
                root.fetchGenres(pageNumber + 1, genres, done);
                return;
            }
            if (genresReload.differs(root.genres, genres)) root.genres = genres;
            root.genresError = "";
            root.genresLoading = false;
            if (done) done(true);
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
            if (root.genres[i] && String(root.genres[i].slug) === root.genreDraft) {
                known = true;
                break;
            }
        }
        if (root.genreDraft.length > 0 && !known) {
            options.push({ label: root.genreDraft, value: root.genreDraft });
        }
        return options;
    }

    function applyFilters() {
        root.queryText = root.searchField.text.trim();
        root.selectedGenre = root.genreDraft;
        root.yearText = root.validYear(root.yearField.text.trim());
        root.watched = root.watchedDraft;
        root.showApplied();
        root.page = 1;
        root.navigate(root.buildPath(1));
        root.loadMovies();
    }

    function clearFilters() {
        root.queryText = "";
        root.selectedGenre = "";
        root.yearText = "";
        root.watched = "all";
        root.showApplied();
        root.page = 1;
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

    Component.onCompleted: root.reload()

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveRead {
        id: moviesRead
        api: root.api
        path: "/api/movies/"
        limit: 24
        failure: "Could not load movies. Try again."
        families: ["catalog"]
    }

    DesktopLiveReload {
        id: genresReload
        families: ["catalog"]
        reload: done => root.fetchGenres(1, [], done)
    }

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

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading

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
                    value: root.genreDraft
                    onOptionSelected: function(value) { root.genreDraft = value; }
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
                    value: root.watchedDraft
                    onOptionSelected: function(value) { root.watchedDraft = value; }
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
                onRetryRequested: moviesRead.load()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !root.loading && root.errorMessage.length === 0 && root.viewMode === "grid"

                Repeater {
                    id: gridRepeaterItem
                    model: DesktopRowModel { items: root.movies }
                    delegate: DesktopMovieCard {
                        movie: JSON.parse(model.json)
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        onChanged: moviesRead.refresh()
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
                    model: DesktopRowModel { items: root.movies }
                    delegate: DesktopMovieRow {
                        width: parent.width
                        movie: JSON.parse(model.json)
                        api: root.api
                        controller: root.controller
                        router: root.router
                        auth: root.auth
                        onChanged: moviesRead.refresh()
                        onAddToCollectionRequested: function(movie) {
                            addDialog.openFor(movie.publicId, movie.title);
                        }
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
}
