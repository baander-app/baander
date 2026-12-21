import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie poster card with the web movie actions: play/resume, watched, favorites, add to
 * collection, remove from this collection and open details. Network writes call `api`
 * directly and emit `changed` so the owning page can refresh.
 */
FocusScope {
    id: root
    property var movie: ({})
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string collectionId: ""

    property bool favorite: false
    property bool favoriteKnown: false
    property var watchedOverride: null
    property bool busy: false
    property string actionError: ""
    property var pendingPlay: null
    property int partyRevision: 0

    readonly property string movieId: root.movie && root.movie.publicId ? String(root.movie.publicId) : ""
    readonly property string movieTitle: root.movie && root.movie.title ? String(root.movie.title) : "Untitled"
    readonly property bool isWatched: root.watchedOverride !== null
        ? root.watchedOverride === true : root.movie && root.movie.watched === true
    readonly property color cardColor: DesktopTheme.color.card
    readonly property var actions: root.buildActions()
    readonly property bool resumable: {
        const video = root.primaryVideo();
        if (!video) return false;
        return Number(video.positionSeconds) > 0 || Number(root.movie.progress) > 0;
    }
    readonly property real progressFraction: {
        const value = Number(root.movie && root.movie.progress);
        return isFinite(value) ? Math.max(0, Math.min(1, value)) : 0;
    }
    readonly property string metaText: root.buildMeta()
    readonly property real posterHeight: Math.round(root.width * 3 / 2)

    readonly property alias poster: posterArt
    readonly property alias titleText: titleLabel
    readonly property alias menuButton: menuButtonItem
    readonly property alias menu: actionMenu
    readonly property alias playButton: playButtonState
    readonly property alias errorLabel: errorText
    readonly property alias party: partyHelper

    signal changed()
    signal openRequested()
    signal addToCollectionRequested(var movie)

    width: 168
    implicitHeight: root.posterHeight + 8 + captionRow.height
    height: implicitHeight
    activeFocusOnTab: true

    onMovieChanged: {
        root.watchedOverride = null;
        root.favoriteKnown = false;
        root.favorite = false;
        root.actionError = "";
        root.pendingPlay = null;
    }

    Component.onCompleted: {
        if (root.api && typeof root.api.getWithQuery === "function" && root.movieId.length > 0) {
            root.refreshFavoriteState();
        }
    }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function primaryVideo() {
        const videoList = root.movie && root.movie.videos ? root.movie.videos : [];
        if (!videoList || videoList.length === 0) return null;
        const preferred = root.movie.defaultVideoPublicId ? String(root.movie.defaultVideoPublicId) : "";
        for (let i = 0; i < videoList.length; ++i) {
            if (videoList[i] && String(videoList[i].publicId) === preferred) return videoList[i];
        }
        return videoList[0];
    }

    function buildMeta() {
        const parts = [];
        if (root.movie && root.movie.year !== undefined && root.movie.year !== null) parts.push(String(root.movie.year));
        if (root.movie && typeof root.movie.rating === "number") parts.push(root.movie.rating.toFixed(1));
        return parts.join(" · ");
    }

    function buildActions() {
        root.partyRevision;
        const list = [];
        list.push({ id: "play", label: root.resumable ? "Resume" : "Play", icon: "play",
                    enabled: root.primaryVideo() !== null && !root.busy });
        list.push({ id: "open", label: "Open details", icon: "info" });
        const partyEntries = partyHelper.menuEntries();
        for (let i = 0; i < partyEntries.length; ++i) list.push(partyEntries[i]);
        list.push({ id: root.isWatched ? "unwatched" : "watched",
                    label: root.isWatched ? "Mark as unwatched" : "Mark as watched", icon: "check",
                    enabled: root.movieId.length > 0 && !root.busy });
        const favoriteKnown = root.favoriteKnown;
        list.push({ id: root.favorite && favoriteKnown ? "unfavorite" : "favorite",
                    label: root.favorite && favoriteKnown ? "Remove from Favorites" : "Add to Favorites",
                    icon: "favorites", enabled: root.movieId.length > 0 && !root.busy });
        list.push({ id: "addToCollection", label: "Add to collection", icon: "plus",
                    enabled: root.movieId.length > 0 && !root.busy });
        if (root.collectionId.length > 0) {
            list.push({ id: "removeFromCollection", label: "Remove from this collection", icon: "trash",
                        danger: true, enabled: root.movieId.length > 0 && !root.busy });
        }
        return list;
    }

    function prepareContextMenu() {
        const videoId = root.movie && root.movie.defaultVideoPublicId
            ? String(root.movie.defaultVideoPublicId) : "";
        partyHelper.prepare("video", videoId, videoId.length === 0);
        root.refreshFavoriteState();
    }

    function refreshFavoriteState() {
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

    function refreshFromServer() {
        const parent = root.parent;
        root.changed();
        if (root.api && typeof root.api.get === "function" && root.movieId.length > 0) {
            root.refreshFavoriteState();
        }
    }

    function openDetail() {
        if (root.movieId.length === 0) return;
        if (root.router && typeof root.router.navigate === "function") {
            root.router.navigate("/movies/" + root.encode(root.movieId));
        }
        root.openRequested();
    }

    function activate() {
        root.openDetail();
    }

    function playMovie() {
        if (root.busy) return;
        const video = root.primaryVideo();
        if (!video || !video.publicId) {
            root.actionError = "This movie is unavailable for playback.";
            return;
        }
        const startSeconds = Number(video.positionSeconds);
        const start = isFinite(startSeconds) && startSeconds > 0 ? startSeconds : 0;
        if (!root.controller || typeof root.controller.playMovieVideo !== "function") {
            root.openDetail();
            return;
        }
        const needsDetail = typeof root.controller.openMovieDetail === "function"
            && root.controller.movieDetail !== undefined;
        if (needsDetail) {
            root.pendingPlay = { publicId: root.movieId, videoId: String(video.publicId), startSeconds: start };
            root.controller.openMovieDetail(root.movieId);
            root.finishPendingPlay();
            return;
        }
        root.actionError = "";
        root.controller.playMovieVideo(String(video.publicId), start);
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

    function markWatched(watched) {
        if (root.busy || root.movieId.length === 0) return;
        if (!root.api || typeof root.api.put !== "function") {
            root.actionError = "Could not update the watched state. Try again.";
            return;
        }
        root.busy = true;
        root.actionError = "";
        const id = root.movieId;
        root.api.put("/api/activity/watched/movie/" + root.encode(id), { watched: watched }, function(response) {
            root.busy = false;
            if (!response || response.ok !== true) {
                root.actionError = response && response.error ? String(response.error)
                    : "Could not update the watched state. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            root.watchedOverride = data && data.watched !== undefined ? data.watched === true : watched;
            root.changed();
        });
    }

    function toggleWatched() {
        root.markWatched(!root.isWatched);
    }

    function toggleFavorite() {
        if (root.busy || root.movieId.length === 0) return;
        if (!root.favoriteKnown) root.refreshFavoriteState();
        if (!root.api) {
            root.actionError = "Could not update Favorites. Try again.";
            return;
        }
        const removing = root.favoriteKnown && root.favorite;
        const path = "/api/user/movies/loved/" + root.encode(root.movieId);
        const done = function(response) {
            root.busy = false;
            if (!response || response.ok !== true) {
                root.actionError = response && response.error ? String(response.error)
                    : "Could not update Favorites. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            root.favorite = data && data.favorited !== undefined ? data.favorited === true : !removing;
            root.favoriteKnown = true;
            root.changed();
        };
        root.busy = true;
        root.actionError = "";
        if (removing && typeof root.api.remove === "function") {
            root.api.remove(path, {}, done);
        } else if (typeof root.api.put === "function") {
            root.api.put(path, {}, done);
        } else {
            root.busy = false;
            root.actionError = "Could not update Favorites. Try again.";
        }
    }

    function removeFromCollection() {
        if (root.busy || root.collectionId.length === 0 || root.movieId.length === 0) return;
        if (!root.api || typeof root.api.remove !== "function") {
            root.actionError = "Could not remove the movie. Try again.";
            return;
        }
        root.busy = true;
        root.actionError = "";
        const path = "/api/movies/collections/" + root.encode(root.collectionId)
            + "/movies/" + root.encode(root.movieId);
        root.api.remove(path, {}, function(response) {
            root.busy = false;
            if (!response || response.ok !== true) {
                root.actionError = response && response.error ? String(response.error)
                    : "Could not remove the movie. Try again.";
                return;
            }
            root.changed();
        });
    }

    function triggerAction(id) {
        if (id === "play") root.playMovie();
        else if (id === "watched") root.markWatched(true);
        else if (id === "unwatched") root.markWatched(false);
        else if (id === "favorite" || id === "unfavorite") root.toggleFavorite();
        else if (id === "addToCollection") root.addToCollectionRequested(root.movie);
        else if (id === "removeFromCollection") root.removeFromCollection();
        else if (id === "open") root.openDetail();
        else if (id.indexOf("party") === 0) partyHelper.trigger(id);
    }

    QtObject {
        id: playButtonState
        readonly property bool enabled: !root.busy && root.primaryVideo() !== null
    }

    Connections {
        target: root.controller
        enabled: root.controller !== null
        ignoreUnknownSignals: true
        function onViewingChanged() { root.finishPendingPlay(); }
    }

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        cursorShape: Qt.PointingHandCursor
        onPressed: function(mouse) {
            if (mouse.button !== Qt.RightButton) return;
            if (actionMenu.opened) actionMenu.close();
            else {
                root.prepareContextMenu();
                actionMenu.showAt(mouse.x, mouse.y);
            }
            mouse.accepted = true;
        }
        onClicked: function(mouse) {
            if (mouse.button !== Qt.LeftButton) return;
            root.forceActiveFocus();
            root.openDetail();
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
            if (!root.activeFocus) return;
            root.openDetail();
            event.accepted = true;
        }
    }

    Rectangle {
        id: cardSurface
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: root.cardColor
        clip: true

        Rectangle {
            id: posterBox
            width: parent.width
            height: root.posterHeight
            color: DesktopTheme.color.muted

            DesktopArtwork {
                id: posterArt
                anchors.fill: parent
                source: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
                iconName: "movies"
                iconSize: 30
            }

            Rectangle {
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.bottom: parent.bottom
                height: 4
                visible: root.progressFraction > 0
                color: DesktopTheme.color.muted

                Rectangle {
                    width: parent.width * root.progressFraction
                    height: parent.height
                    color: DesktopTheme.color.primary
                }
            }

            DesktopBadge {
                anchors.left: parent.left
                anchors.top: parent.top
                anchors.margins: 8
                text: "Watched"
                variant: "success"
                visible: root.isWatched
            }
        }

        Item {
            id: captionRow
            x: 8
            y: posterBox.height + 4
            width: parent.width - 16
            height: Math.max(captionColumn.implicitHeight, menuButtonItem.height)

            Column {
                id: captionColumn
                width: parent.width - menuButtonItem.width - 4
                spacing: 2

                DesktopText {
                    id: titleLabel
                    objectName: "movieCardTitle"
                    width: parent.width
                    text: root.movieTitle
                    typeRole: DesktopTheme.text.bodySm
                    fontWeight: 500
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    width: parent.width
                    visible: text.length > 0
                    text: root.metaText
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }

                DesktopText {
                    id: errorText
                    objectName: "movieCardError"
                    width: parent.width
                    visible: text.length > 0
                    text: root.actionError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                    maximumLineCount: 2
                }
            }

            DesktopIconButton {
                id: menuButtonItem
                objectName: "movieCardMenu"
                anchors.right: parent.right
                anchors.top: parent.top
                iconName: "more"
                tooltip: "Options for " + root.movieTitle
                size: "iconXs"
                variant: "ghost"
                enabled: !root.busy
                onClicked: {
                    if (actionMenu.opened) actionMenu.close();
                    else actionMenu.showAt(-menuButtonItem.width, root.height - 28);
                }
            }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 1000
        radius: DesktopTheme.radius.lg + DesktopTheme.focus.ringOffset
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }

    DesktopMenu {
        id: actionMenu
        objectName: "movieCardActionMenu"
        width: 220
        model: root.actions
        onTriggered: function(id) { root.triggerAction(id); }
        onOpened: root.prepareContextMenu()
    }

    DesktopPartyActions {
        id: partyHelper
        api: root.api
        auth: root.auth
        router: root.router
        controller: root.controller
    }

    Connections {
        target: partyHelper
        function onChanged() { root.partyRevision += 1; }
    }
}
