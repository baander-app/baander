import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie detail: metadata, versions, play/resume/start over, disc menu, watched and favorite
 * actions, add to collection, genres/franchise links, extras, credits and viewing progress.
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
    property bool favorite: false
    property bool favoriteKnown: false
    property bool favoriteBusy: false
    property var watchedOverride: null
    property bool watchedBusy: false
    property string selectedVideoId: ""
    property string actionError: ""
    property var pendingPlay: null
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
    readonly property bool unplayable: root.selectedVideo !== null
        && root.selectedVideo.source && root.selectedVideo.source.playable === false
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
    readonly property bool isWatched: root.watchedOverride !== null
        ? root.watchedOverride === true : (root.movie && root.movie.watched === true)
    readonly property bool hasMovie: root.movie !== null && root.movie !== undefined
    readonly property string displayTitle: root.hasMovie && root.movie.title
        ? String(root.movie.title) : (root.notFound ? "Movie unavailable" : "Movie")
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
    readonly property alias actionErrorText: actionErrorLabel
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
        if (root.movie.runtime !== undefined && root.movie.runtime !== null) parts.push(root.movie.runtime + " min");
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
        root.actionError = "";
        root.pendingPlay = null;
        root.watchedOverride = null;
        root.favorite = false;
        root.favoriteKnown = false;
        root.movie = null;
        root.notFound = false;
        root.errorMessage = "";
        if (root.controller && typeof root.controller.openMovieDetail === "function"
                && root.movieId.length > 0) {
            root.controller.openMovieDetail(root.movieId);
        }
        if (!root.api || typeof root.api.get !== "function" || root.movieId.length === 0) {
            root.loading = false;
            root.movie = null;
            return;
        }
        root.loading = true;
        root.api.get("/api/movies/" + root.encode(root.movieId), function(response) {
            root.loading = false;
            if (!response || response.ok !== true) {
                if (response && response.status === 404) {
                    root.notFound = true;
                    root.movie = null;
                    return;
                }
                root.errorMessage = response && response.error ? String(response.error)
                    : "Failed to load movie.";
                root.movie = null;
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || typeof data !== "object") {
                root.errorMessage = "Failed to load movie.";
                root.movie = null;
                return;
            }
            root.movie = data;
            root.selectedVideoId = data.defaultVideoPublicId ? String(data.defaultVideoPublicId)
                : (data.videos && data.videos.length > 0 && data.videos[0].publicId
                    ? String(data.videos[0].publicId) : "");
            root.errorMessage = "";
            root.loadCredits(1);
            root.loadFavoriteState();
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

    function loadFavoriteState() {
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.movieId.length === 0) return;
        const id = root.movieId;
        root.api.getWithQuery("/api/user/movies/loved/state", { movieIds: id }, function(response) {
            if (!response || response.ok !== true) return;
            const data = response.data && response.data.data !== undefined ? response.data.data : response.data;
            const state = data && typeof data === "object" ? data : {};
            root.favorite = state[id] === true;
            root.favoriteKnown = true;
        });
    }

    function finishPendingPlay() {
        if (!root.pendingPlay || !root.controller) return;
        const detail = root.controller.movieDetail;
        if (!detail || typeof detail !== "object") return;
        if (String(detail.publicId || "") !== String(root.pendingPlay.publicId)) return;
        const pending = root.pendingPlay;
        root.pendingPlay = null;
        root.actionError = "";
        if (typeof root.controller.playMovieVideo === "function") {
            root.controller.playMovieVideo(pending.videoId, pending.startSeconds);
        }
    }

    function playVideo(videoId, startSeconds) {
        if (!videoId) {
            root.actionError = "This movie is unavailable for playback.";
            return;
        }
        if (!root.controller || typeof root.controller.playMovieVideo !== "function") {
            root.actionError = "Playback is unavailable.";
            return;
        }
        const startValue = Number(startSeconds);
        const start = isFinite(startValue) && startValue > 0 ? startValue : 0;
        const needsWait = typeof root.controller.openMovieDetail === "function"
            && root.controller.movieDetail !== undefined;
        if (needsWait) {
            root.pendingPlay = { publicId: root.movieId, videoId: String(videoId), startSeconds: start };
            const detail = root.controller.movieDetail;
            if (!detail || typeof detail !== "object"
                    || String(detail.publicId || "") !== root.movieId) {
                root.controller.openMovieDetail(root.movieId);
            }
            root.finishPendingPlay();
            return;
        }
        root.actionError = "";
        root.controller.playMovieVideo(String(videoId), start);
    }

    function playSelected() {
        const video = root.selectedVideo;
        if (!video) {
            root.actionError = "This movie is unavailable for playback.";
            return;
        }
        if (root.unplayable) {
            root.actionError = root.unplayableReason;
            return;
        }
        root.playVideo(String(video.publicId), root.resumable ? root.resumeSeconds : 0);
    }

    function startOver() {
        const video = root.selectedVideo;
        if (!video || root.unplayable) return;
        root.playVideo(String(video.publicId), 0);
    }

    function openDiscMenu() {
        const video = root.selectedVideo;
        if (!video || !root.hasDiscMenu) return;
        root.playVideo(String(video.publicId), 0);
    }

    function markWatched(watched) {
        if (root.watchedBusy || root.movieId.length === 0) return;
        if (!root.api || typeof root.api.put !== "function") {
            root.actionError = "Could not update the watched state. Try again.";
            return;
        }
        root.watchedBusy = true;
        root.actionError = "";
        const id = root.movieId;
        root.api.put("/api/activity/watched/movie/" + root.encode(id), { watched: watched }, function(response) {
            root.watchedBusy = false;
            if (!response || response.ok !== true) {
                root.actionError = response && response.error ? String(response.error)
                    : "Could not update the watched state. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            root.watchedOverride = data && data.watched !== undefined ? data.watched === true : watched;
        });
    }

    function toggleWatched() { root.markWatched(!root.isWatched); }

    function toggleFavorite() {
        if (root.favoriteBusy || root.movieId.length === 0) return;
        if (!root.favoriteKnown) root.loadFavoriteState();
        if (!root.api) return;
        const removing = root.favoriteKnown && root.favorite;
        const path = "/api/user/movies/loved/" + root.encode(root.movieId);
        root.favoriteBusy = true;
        root.actionError = "";
        const done = function(response) {
            root.favoriteBusy = false;
            if (!response || response.ok !== true) {
                root.actionError = response && response.error ? String(response.error)
                    : "Could not update Favorites. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            root.favorite = data && data.favorited !== undefined ? data.favorited === true : !removing;
            root.favoriteKnown = true;
        };
        if (removing && typeof root.api.remove === "function") {
            root.api.remove(path, {}, done);
        } else if (typeof root.api.put === "function") {
            root.api.put(path, {}, done);
        } else {
            root.favoriteBusy = false;
        }
    }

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
        root.movie = Object.assign({}, base, updated);
        root.actionError = "";
    }

    function playExtra(extra) {
        if (!extra) return;
        if (!root.controller || typeof root.controller.playViewingItem !== "function") {
            root.actionError = "Playback is unavailable.";
            return;
        }
        const position = Number(extra.positionSeconds) > 0 ? Number(extra.positionSeconds) : 0;
        const label = extra.disc ? "Title " + String(extra.disc.title)
            : String(extra.kind || "extra").replace(/_/g, " ");
        root.controller.playViewingItem({
            titleKind: "extra",
            titleId: extra.placementPublicId ? String(extra.placementPublicId) : String(extra.publicId || ""),
            videoId: extra.videoPublicId ? String(extra.videoPublicId) : String(extra.publicId || ""),
            title: label,
            positionSeconds: position
        });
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

    Connections {
        target: root.controller
        enabled: root.controller !== null
        ignoreUnknownSignals: true
        function onViewingChanged() { root.finishPendingPlay(); }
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
                        enabled: root.selectedVideo !== null && !root.unplayable
                        onClicked: root.playSelected()
                    }

                    DesktopButton {
                        id: startOverButtonItem
                        objectName: "movieStartOverButton"
                        text: "Start Over"
                        variant: "secondary"
                        size: "md"
                        visible: root.resumable
                        enabled: root.selectedVideo !== null && !root.unplayable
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
                        enabled: !root.watchedBusy
                        onClicked: root.toggleWatched()
                    }

                    DesktopButton {
                        id: favoriteButtonItem
                        objectName: "movieFavoriteButton"
                        text: root.favoriteKnown && root.favorite ? "Remove from Favorites" : "Add to Favorites"
                        iconName: "favorites"
                        variant: "secondary"
                        size: "md"
                        enabled: !root.favoriteBusy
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
                        id: editButtonItem
                        objectName: "movieEditButton"
                        visible: root.canEditMovie
                        text: "Edit metadata"
                        iconName: "edit"
                        variant: "secondary"
                        size: "md"
                        onClicked: root.openEditDialog()
                    }
                }

                DesktopText {
                    id: actionErrorLabel
                    objectName: "movieActionError"
                    width: parent.width
                    visible: text.length > 0
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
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

                        DesktopText {
                            width: parent.width
                            visible: root.movie && root.movie.metadataSource
                                && String(root.movie.metadataSource).length > 0
                            text: root.movie && root.movie.metadataSource
                                ? "Metadata: " + String(root.movie.metadataSource) : ""
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }
                }

                DesktopExtrasRow {
                    id: extrasRowItem
                    width: parent.width
                    extras: root.extras
                    onPlayRequested: function(extra) { root.playExtra(extra); }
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
