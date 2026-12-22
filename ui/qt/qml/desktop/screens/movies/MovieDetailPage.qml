import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie detail: metadata, versions, play/resume/start over, disc menu, watched and favorite
 * actions, add to collection, genres/franchise links, extras, credits and viewing progress. The
 * watched and Favorites buttons and the action menu share the state of one `DesktopVideoMenu`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.movie"
    property string title: root.displayTitle

    property var movie: null
    property bool loading: false
    property string errorMessage: ""
    property bool notFound: false
    property string selectedVideoId: ""
    property var credits: []
    property var creditsMeta: ({})
    property bool creditsLoading: false
    property string creditsError: ""
    property int creditsPage: 1

    readonly property string movieId: root.param("publicId")
    readonly property var videos: root.movie && root.movie.videos ? root.movie.videos : []
    readonly property var selectedVideo: root.resolveSelectedVideo()
    readonly property var selectedSource: root.selectedVideo && root.selectedVideo.source
        ? root.selectedVideo.source : ({})
    readonly property bool unplayable: root.selectedSource.playable === false
    readonly property string unplayableReason: {
        if (!root.unplayable) return "";
        const reason = root.selectedVideo.source.unavailableReason
            ? String(root.selectedVideo.source.unavailableReason) : "";
        if (reason === "disc_title_requires_encoding") return "This disc needs a server that encodes video.";
        return "This version cannot play on this server.";
    }
    readonly property bool hasDiscMenu: root.selectedVideo !== null
        && root.selectedSource.menu === true && !root.unplayable
    readonly property bool resumable: root.resumeSeconds > 0
    readonly property real resumeSeconds: {
        if (!root.selectedVideo) return 0;
        const value = Number(root.selectedVideo.positionSeconds);
        return isFinite(value) && value > 0 ? value : 0;
    }
    readonly property string resumeNotice: root.resumable
        ? "Resume from " + root.formatTime(root.resumeSeconds) : ""
    readonly property bool favorite: videoMenu.favorite
    readonly property bool favoriteKnown: videoMenu.favoriteKnown
    readonly property bool isWatched: videoMenu.isWatched
    readonly property bool hasMovie: root.movie !== null && root.movie !== undefined
    readonly property string displayTitle: root.hasMovie && root.movie.title
        ? String(root.movie.title) : (root.notFound ? "Movie unavailable" : "Movie")
    readonly property string runtimeText: root.hasMovie && root.movie.runtime
        ? Math.floor(root.movie.runtime / 60) + "h " + root.movie.runtime % 60 + "m" : ""
    readonly property string metadataText: root.buildMetadata()
    readonly property string overviewText: root.hasMovie
        ? String(root.movie.overview || root.movie.summary || "") : ""
    readonly property string genresText: root.buildGenres()
    readonly property var movieGenres: root.movie && root.movie.genres ? root.movie.genres : []
    readonly property var extras: root.movie && root.movie.extras ? root.movie.extras : []
    readonly property real progressFraction: root.hasMovie && root.movie.progress
        ? Math.max(0, Math.min(1, Number(root.movie.progress))) : 0
    readonly property int tmdbCollectionId: root.hasMovie && root.movie.tmdbCollectionId !== undefined
        && root.movie.tmdbCollectionId !== null ? Number(root.movie.tmdbCollectionId) : 0
    readonly property bool canEditMovie: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            const role = String(roles[i]);
            if (role === "ROLE_ADMIN" || role === "ROLE_SUPER_ADMIN") return true;
        }
        if (typeof root.auth.hasRole === "function") {
            return root.auth.hasRole("ROLE_ADMIN") === true || root.auth.hasRole("ROLE_SUPER_ADMIN") === true;
        }
        return false;
    }
    readonly property bool empty: !root.loading && root.errorMessage.length === 0 && (root.notFound || !root.hasMovie)
    readonly property string emptyText: root.notFound ? "This movie is no longer in your library."
        : "Could not load this movie."

    readonly property alias stateView: stateViewItem
    readonly property alias playButton: playButtonItem
    readonly property alias startOverButton: startOverButtonItem
    readonly property alias discMenuButton: discMenuButtonItem
    readonly property alias watchedButton: watchedButtonItem
    readonly property alias favoriteButton: favoriteButtonItem
    readonly property alias addToCollectionButton: addToCollectionButtonItem
    readonly property alias editButton: editButtonItem
    readonly property alias editDialog: editDialogItem
    readonly property alias versionCombo: versionComboItem
    readonly property alias menu: videoMenu
    readonly property alias details: detailsSection
    readonly property alias extrasRow: extrasRowItem
    readonly property alias creditsList: creditsListControl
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

    function navigate(path) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(path);
    }

    function formatTime(seconds) {
        if (typeof seconds !== "number" || !isFinite(seconds) || seconds < 0) return "0:00";
        const total = Math.round(seconds);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = value => value < 10 ? "0" + value : String(value);
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function resolveSelectedVideo() {
        if (!root.hasMovie || root.videos.length === 0) return null;
        if (root.selectedVideoId.length > 0) {
            for (let i = 0; i < root.videos.length; ++i) {
                if (root.videos[i] && String(root.videos[i].publicId) === root.selectedVideoId) {
                    return root.videos[i];
                }
            }
        }
        const preferred = root.movie.defaultVideoPublicId ? String(root.movie.defaultVideoPublicId) : "";
        for (let i = 0; i < root.videos.length; ++i) {
            if (root.videos[i] && String(root.videos[i].publicId) === preferred) return root.videos[i];
        }
        return root.videos[0];
    }

    function buildMetadata() {
        if (!root.hasMovie) return "";
        const parts = [];
        if (root.movie.year !== undefined && root.movie.year !== null) parts.push(String(root.movie.year));
        if (root.runtimeText.length > 0) parts.push(root.runtimeText);
        if (typeof root.movie.rating === "number") parts.push(root.movie.rating.toFixed(1) + " rating");
        return parts.join(" · ");
    }

    function buildGenres() {
        if (!root.hasMovie || !root.movie.genres) return "";
        const names = [];
        for (let i = 0; i < root.movie.genres.length; ++i) {
            if (root.movie.genres[i] && root.movie.genres[i].name) names.push(String(root.movie.genres[i].name));
        }
        return names.join(" · ");
    }

    function load() {
        root.credits = [];
        root.creditsMeta = {};
        root.creditsError = "";
        root.movie = null;
        root.notFound = false;
        root.errorMessage = "";
        if (!root.api || typeof root.api.get !== "function" || root.movieId.length === 0) {
            root.loading = false;
            root.movie = null;
            return;
        }
        root.loading = true;
        root.readMovie(function(response) {
            if (root.hasMovie) {
                root.loadCredits(1);
                videoMenu.loadFavorite();
            } else if (response && response.status === 404) {
                root.notFound = true;
            } else {
                root.errorMessage = response && response.error ? String(response.error) : "Failed to load movie.";
            }
            root.loading = false;
        });
    }

    /** Takes over the movie of an answer that carries one; the page keeps the one it has otherwise. */
    function readMovie(done) {
        root.api.get("/api/movies/" + root.encode(root.movieId), function(response) {
            const data = response && response.ok === true && response.data ? response.data.data : null;
            if (data && typeof data === "object") {
                root.movie = data;
                if (!root.videos.some(video => String(video.publicId) === root.selectedVideoId)) {
                    root.selectedVideoId = root.selectedVideo ? String(root.selectedVideo.publicId) : "";
                }
            }
            done(response);
        });
    }

    function reload() { root.load(); }

    function loadCredits(page) {
        root.creditsPage = Math.max(1, Number(page) || 1);
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.movieId.length === 0) {
            root.creditsLoading = false;
            root.creditsError = "";
            return;
        }
        root.creditsLoading = true;
        root.creditsError = "";
        const requested = root.creditsPage;
        root.api.getWithQuery("/api/movies/" + root.encode(root.movieId) + "/credits",
                              { page: requested, limit: 50 }, function(response) {
            if (root.creditsPage !== requested) return;
            root.creditsLoading = false;
            if (!response || response.ok !== true) {
                root.creditsError = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                root.credits = [];
                return;
            }
            const body = response.data || {};
            root.credits = Array.isArray(body.data) ? body.data : [];
            root.creditsMeta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.creditsError = "";
        });
    }

    function playSelected() { videoMenu.play(); }

    function startOver() { videoMenu.playFrom(0); }

    function openDiscMenu() {
        const video = root.selectedVideo;
        if (!video || !root.hasDiscMenu) return;
        if (!root.controller || typeof root.controller.openDiscMenu !== "function") {
            DesktopToasts.error("Playback is unavailable.");
            return;
        }
        root.controller.openDiscMenu({
            titleKind: "movie",
            titleId: root.movieId,
            videoId: String(video.publicId),
            title: root.displayTitle,
            positionSeconds: root.resumeSeconds,
            format: root.selectedSource.format ? String(root.selectedSource.format) : "",
            // The menu can start a title the movie lists as an extra, which has its own progress.
            extras: root.extras
                .filter(extra => extra && extra.videoPublicId && extra.placementPublicId)
                .map(extra => ({ videoId: String(extra.videoPublicId), titleId: String(extra.placementPublicId) }))
        });
    }

    function toggleWatched() { videoMenu.markWatched(!root.isWatched); }

    function toggleFavorite() { videoMenu.setFavorite(!root.favorite); }

    function openAddDialog() {
        if (!root.hasMovie) return;
        root.addDialog.openFor(root.movieId, root.displayTitle);
    }

    function openEditDialog() {
        if (!root.hasMovie || !root.canEditMovie) return;
        root.editDialog.openFor(root.movie);
    }

    function applyEditedMovie(updated) {
        if (!updated || typeof updated !== "object") return;
        const base = root.movie && typeof root.movie === "object" ? root.movie : {};
        root.movie = Object.assign({}, base, updated, { watched: root.isWatched });
    }

    function openGenre(genre) {
        if (!genre) return;
        root.navigate("/movies/browse?genre=" + root.encode(genre.slug));
    }

    function openFranchise() {
        if (root.tmdbCollectionId <= 0) return;
        root.navigate("/movies/franchises/" + root.tmdbCollectionId);
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.navigate("/people/" + root.encode(publicId));
    }

    function versionLabel(video, index) {
        let label = "Version " + (index + 1);
        const source = video && video.source ? video.source : {};
        if (source.kind === "disc") {
            label += " · " + (source.format === "bluray" ? "Blu-ray" : "DVD");
        } else if (video && video.width && video.height) {
            label += " · " + video.width + " × " + video.height;
        }
        return label;
    }

    function versionOptions() {
        const options = [];
        for (let i = 0; i < root.videos.length; ++i) {
            const video = root.videos[i];
            if (!video || !video.publicId) continue;
            options.push({ value: String(video.publicId), label: root.versionLabel(video, i) });
        }
        return options;
    }

    Component.onCompleted: root.load()

    // Closing the player leaves a new position behind.
    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() {
            if (root.controller.playerOpen !== true && root.hasMovie) root.readMovie(function() {});
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading && !root.creditsLoading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            RowLayout {
                width: parent.width
                spacing: 10

                DesktopButton {
                    objectName: "movieBackButton"
                    Layout.alignment: Qt.AlignVCenter
                    text: "Back"
                    iconName: "chevron-left"
                    variant: "ghost"
                    size: "sm"
                    onClicked: {
                        if (root.router && typeof root.router.canGoBack === "boolean" && root.router.canGoBack
                                && typeof root.router.back === "function") root.router.back();
                        else root.navigate("/movies/browse");
                    }
                }

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: root.displayTitle
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: root.notFound ? "Movie unavailable" : "Movie"
                emptyDescription: root.emptyText
                loadingText: "Loading movie…"
                onRetryRequested: root.load()
            }

            Column {
                width: parent.width
                spacing: 18
                visible: root.hasMovie && !root.loading && root.errorMessage.length === 0

                Flow {
                    width: parent.width
                    spacing: 8

                    DesktopButton {
                        id: playButtonItem
                        objectName: "moviePlayButton"
                        text: root.resumable ? "Resume" : "Play"
                        iconName: "play"
                        variant: "primary"
                        size: "md"
                        enabled: videoMenu.playable
                        onClicked: root.playSelected()
                    }

                    DesktopButton {
                        id: startOverButtonItem
                        objectName: "movieStartOverButton"
                        text: "Start Over"
                        variant: "secondary"
                        size: "md"
                        visible: root.resumable
                        enabled: videoMenu.playable
                        onClicked: root.startOver()
                    }

                    DesktopButton {
                        id: discMenuButtonItem
                        objectName: "movieDiscMenuButton"
                        text: "Disc menu"
                        iconName: "disc"
                        variant: "outline"
                        size: "md"
                        visible: root.hasDiscMenu
                        onClicked: root.openDiscMenu()
                    }

                    DesktopComboBox {
                        id: versionComboItem
                        objectName: "movieVersionCombo"
                        visible: root.videos.length > 1
                        width: 190
                        options: root.versionOptions()
                        value: root.selectedVideoId
                        onOptionSelected: function(value) { root.selectedVideoId = value; }
                    }

                    DesktopButton {
                        id: watchedButtonItem
                        objectName: "movieWatchedButton"
                        text: root.isWatched ? "Mark as unwatched" : "Mark as watched"
                        iconName: root.isWatched ? "close" : "check"
                        variant: "secondary"
                        size: "md"
                        enabled: !videoMenu.busy
                        onClicked: root.toggleWatched()
                    }

                    DesktopButton {
                        id: favoriteButtonItem
                        objectName: "movieFavoriteButton"
                        text: root.favorite ? "Remove from Favorites" : "Add to Favorites"
                        iconName: "favorites"
                        variant: "secondary"
                        size: "md"
                        enabled: !videoMenu.busy
                        onClicked: root.toggleFavorite()
                    }

                    DesktopButton {
                        id: addToCollectionButtonItem
                        objectName: "movieAddToCollectionButton"
                        text: "Add to collection"
                        iconName: "plus"
                        variant: "secondary"
                        size: "md"
                        onClicked: root.openAddDialog()
                    }

                    DesktopButton {
                        objectName: "movieDownloadButton"
                        visible: videoMenu.download.available
                        text: "Download…"
                        iconName: "download"
                        variant: "secondary"
                        size: "md"
                        onClicked: videoMenu.trigger("download")
                    }

                    DesktopButton {
                        id: editButtonItem
                        objectName: "movieEditButton"
                        visible: root.canEditMovie
                        text: "Edit metadata"
                        iconName: "edit"
                        variant: "secondary"
                        size: "md"
                        onClicked: root.openEditDialog()
                    }

                    DesktopIconButton {
                        id: menuButtonItem
                        objectName: "movieMenuButton"
                        iconName: "more"
                        tooltip: "Options for " + root.displayTitle
                        variant: "ghost"
                        enabled: !videoMenu.busy
                        onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
                    }
                }

                Rectangle {
                    width: parent.width
                    height: 220
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.muted
                    clip: true

                    DesktopArtwork {
                        anchors.fill: parent
                        source: root.movie && (root.movie.backdropUrl || root.movie.posterUrl)
                            ? String(root.movie.backdropUrl || root.movie.posterUrl) : ""
                        iconName: "movies"
                        iconSize: 42
                    }
                }

                Item {
                    id: movieHeaderArea
                    objectName: "movieHeaderArea"
                    width: parent.width
                    height: movieInfoRow.height

                    MouseArea {
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        onPressed: function(mouse) { videoMenu.openAt(movieHeaderArea, mouse.x, mouse.y); }
                    }

                    RowLayout {
                        id: movieInfoRow
                        width: parent.width
                        spacing: 22

                        readonly property real posterWidth: Math.min(200, Math.max(120, width * 0.3))

                        Rectangle {
                            Layout.preferredWidth: movieInfoRow.posterWidth
                            Layout.preferredHeight: movieInfoRow.posterWidth * 1.5
                            Layout.alignment: Qt.AlignTop
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.muted
                            clip: true

                            DesktopArtwork {
                                anchors.fill: parent
                                source: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
                                iconName: "movies"
                                iconSize: 38
                            }
                        }

                        Column {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            Layout.alignment: Qt.AlignTop
                            spacing: 10

                            DesktopText {
                                width: parent.width
                                text: root.displayTitle
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                width: parent.width
                                visible: text.length > 0
                                text: root.metadataText
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                objectName: "movieTagline"
                                width: parent.width
                                visible: root.hasMovie && !!root.movie.tagline
                                text: visible ? "“" + root.movie.tagline + "”" : ""
                                typeRole: DesktopTheme.text.body
                                font.italic: true
                                color: DesktopTheme.color.mutedForeground
                                fit: "wrap"
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.isWatched
                                text: "Watched"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.success
                            }

                            Rectangle {
                                width: Math.min(320, parent.width)
                                height: 6
                                radius: 3
                                visible: !root.isWatched && root.progressFraction > 0
                                color: DesktopTheme.color.muted

                                Rectangle {
                                    width: parent.width * root.progressFraction
                                    height: parent.height
                                    radius: 3
                                    color: DesktopTheme.color.primary
                                }
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.resumeNotice.length > 0
                                text: root.resumeNotice
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.unplayable
                                text: root.unplayableReason
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.warning
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                width: parent.width
                                text: root.overviewText
                                visible: text.length > 0
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.cardForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            Flow {
                                width: parent.width
                                spacing: 8

                                DesktopButton {
                                    visible: root.tmdbCollectionId > 0
                                    text: root.movie && root.movie.collectionName
                                        ? String(root.movie.collectionName) : "View franchise"
                                    variant: "link"
                                    size: "sm"
                                    onClicked: root.openFranchise()
                                }

                                Repeater {
                                    model: root.movieGenres
                                    delegate: DesktopButton {
                                        text: modelData && modelData.name ? String(modelData.name) : String(modelData && modelData.slug || "Genre")
                                        variant: "link"
                                        size: "sm"
                                        onClicked: root.openGenre(modelData)
                                    }
                                }
                            }

                            DesktopMetadataAttribution {
                                objectName: "movieAttribution"
                                width: parent.width
                                provider: root.hasMovie ? String(root.movie.metadataSource || "") : ""
                            }
                        }
                    }
                }

                MovieDetailsSection {
                    id: detailsSection
                    width: parent.width
                    movie: root.movie
                    runtimeText: root.runtimeText
                    versions: root.videos.map((video, index) => ({
                        label: root.versionLabel(video, index), durationText: root.formatTime(video.duration)
                    }))
                }

                DesktopExtrasRow {
                    id: extrasRowItem
                    width: parent.width
                    api: root.api
                    extras: root.extras
                    ownerTitle: root.displayTitle
                    onPlayRequested: function(extra) { root.controller.playViewingItem(extra); }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    credits: root.credits
                    loading: root.creditsLoading
                    errorMessage: root.creditsError
                    meta: root.creditsMeta
                    title: "Credits"
                    onRetryRequested: root.loadCredits(root.creditsPage)
                    onPageRequested: function(page) { root.loadCredits(page); }
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopVideoMenu {
        id: videoMenu
        api: root.api
        controller: root.controller
        router: root.router
        auth: root.auth
        item: root.movie
        videoId: root.selectedVideoId
        showOpenDetails: false
        onAddToCollectionRequested: root.openAddDialog()
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }

    DesktopMovieEditDialog {
        id: editDialogItem
        api: root.api
        movie: root.movie
        onMovieUpdated: function(updated) { root.applyEditedMovie(updated); }
        onSaved: function(updated) { root.applyEditedMovie(updated); }
    }
}
