import QtQuick
import Baander.Desktop.Components

/**
 * The action menu of one movie or episode: play or resume, details, party entries, watched,
 * downloads, and for a movie Favorites and collections. Cards, list rows and detail pages place one
 * and open it with `openAt()`. `changed` follows every saved change, so the owner can read its data
 * again.
 */
Item {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null

    /** `movie` or `episode`. */
    property string kind: "movie"
    /** A movie or episode resource, or a viewing item with `titleId`, `videoId` and `positionSeconds`. */
    property var item: ({})
    /** The collection the owner lists the movie in, which adds the entry that removes it from there. */
    property string collectionId: ""
    property bool showOpenDetails: true
    /** The version Play starts; empty for the title's default one. */
    property string videoId: ""
    /**
     * Entries of the owner in `DesktopMenu`'s format; choosing one emits `extraTriggered(id)`.
     * They carry no icon: the menu already has the three the design language allows.
     */
    property var extraEntries: []

    property bool favorite: false
    property bool favoriteKnown: false
    property bool favoriteUnavailable: false
    /** Counts the saved changes of the favorite, which outdate the answers of reads begun before them. */
    property int favoriteWrites: 0
    property var watchedOverride: null
    property bool busy: false

    readonly property string titleId: String((root.item && (root.item.titleId || root.item.publicId)) || "")
    readonly property string title: String((root.item && (root.item.title || root.item.name)) || "Untitled")
    /** The file a party plays; empty when the title has no default one. */
    readonly property string defaultVideoId: String((root.item && (root.item.videoId || root.item.defaultVideoPublicId)) || "")
    readonly property var video: root.findVideo()
    readonly property bool playable: root.video !== null
        && !(root.video.source && root.video.source.playable === false)
    readonly property bool resumable: root.video !== null
        && (Number(root.video.positionSeconds) > 0 || (root.videoId === "" && Number(root.item.progress) > 0))
    readonly property bool watchedKnown: root.watchedOverride !== null
        || (!!root.item && root.item.watched !== undefined && root.item.watched !== null)
    readonly property bool isWatched: root.watchedOverride !== null
        ? root.watchedOverride === true : !!root.item && root.item.watched === true
    readonly property var entries: root.buildEntries()

    readonly property alias menu: menuPopup
    readonly property alias party: partyHelper
    readonly property alias download: downloadHelper

    signal changed()
    signal detailsOpened()
    signal addToCollectionRequested(var movie)
    signal extraTriggered(string id)

    onItemChanged: root.watchedOverride = null
    // Titles carry no favorite state, so it outlives a refresh of the same title.
    onTitleIdChanged: {
        root.favorite = false;
        root.favoriteKnown = false;
        root.favoriteUnavailable = false;
    }

    function findVideo() {
        if (!root.item) return null;
        if (root.item.videoId) {
            return { publicId: root.defaultVideoId, positionSeconds: root.item.positionSeconds };
        }
        const videos = root.item.videos || [];
        const wanted = root.videoId || root.defaultVideoId;
        for (let i = 0; i < videos.length; ++i) {
            if (videos[i] && String(videos[i].publicId) === wanted) return videos[i];
        }
        return videos.length > 0 ? videos[0] : null;
    }

    function buildEntries() {
        const writable = root.titleId.length > 0 && !root.busy;
        const list = [{ id: "play", label: root.resumable ? "Resume" : "Play", icon: "play",
                        enabled: root.playable }];
        if (root.showOpenDetails) list.push({ id: "open", label: "Open details" });
        list.push(...partyHelper.menuEntries());
        if (!root.watchedKnown || !root.isWatched) {
            list.push({ id: "watched", label: "Mark as watched", enabled: writable });
        }
        if (!root.watchedKnown || root.isWatched) {
            list.push({ id: "unwatched", label: "Mark as unwatched", enabled: writable });
        }
        list.push(...downloadHelper.entries);
        for (let i = 0; i < root.extraEntries.length; ++i) list.push(root.extraEntries[i]);
        if (root.kind !== "movie") return list;
        list.push({ id: root.favorite ? "unfavorite" : "favorite",
                    label: root.favoriteUnavailable ? "Favorite status unavailable"
                        : (root.favorite ? "Remove from Favorites" : "Add to Favorites"),
                    icon: "favorites", enabled: writable && root.favoriteKnown });
        list.push({ id: "addToCollection", label: "Add to collection", enabled: writable });
        if (root.collectionId.length > 0) {
            list.push({ id: "removeFromCollection", label: "Remove from this collection", icon: "trash",
                        danger: true, enabled: writable });
        }
        return list;
    }

    /** An episode's name says little in a list of files, so its series and number come first. */
    function downloadTitle() {
        if (root.kind !== "episode" || !root.item) return root.title;
        const pad = number => String(number).padStart(2, "0");
        const number = root.item.seasonNumber && root.item.episodeNumber
            ? "S" + pad(root.item.seasonNumber) + "E" + pad(root.item.episodeNumber) : "";
        return [root.item.seriesName || root.item.seriesTitle || "", number, root.title]
            .filter(part => part.length > 0).join(" · ");
    }

    /** Opens the menu at a point of `source`, or closes it when it is open. */
    function openAt(source, x, y) {
        if (menuPopup.opened) {
            menuPopup.close();
            return;
        }
        const point = root.mapFromItem(source, x, y);
        if (root.kind === "episode") {
            partyHelper.prepare("episode", root.titleId, root.video === null, root.defaultVideoId);
        } else {
            partyHelper.prepare("video", root.defaultVideoId, false);
            root.loadFavorite();
        }
        downloadHelper.prepare();
        menuPopup.showAt(point.x, point.y);
    }

    /** Reads whether the movie is a favorite. With `done(ok)`, a failed read keeps what is shown. */
    function loadFavorite(done) {
        const id = root.titleId;
        const writes = root.favoriteWrites;
        helper.get("/api/user/movies/loved/state", { movieIds: id }, function(response) {
            const current = id === root.titleId && writes === root.favoriteWrites;
            const ok = helper.ok(response);
            if (current && ok) {
                root.favorite = (helper.payload(response) || {})[id] === true;
                root.favoriteKnown = true;
            }
            if (current && (ok || !done)) root.favoriteUnavailable = !ok;
            if (done) done(current && ok);
        });
    }

    function openDetails() {
        if (root.titleId.length === 0) return;
        if (root.router) {
            root.router.navigate((root.kind === "episode" ? "/tv/episodes/" : "/movies/")
                + encodeURIComponent(root.titleId));
        }
        root.detailsOpened();
    }

    function play() { root.playFrom(root.video ? root.video.positionSeconds : 0); }

    function playFrom(seconds) {
        if (!root.playable) {
            DesktopToasts.error("This " + root.kind + " is unavailable for playback.");
            return;
        }
        if (!root.controller || typeof root.controller.playViewingItem !== "function") {
            DesktopToasts.error("Playback is unavailable.");
            return;
        }
        root.controller.playViewingItem({
            titleKind: root.kind,
            titleId: root.titleId,
            videoId: String(root.video.publicId),
            title: root.title,
            positionSeconds: Math.max(0, Number(seconds) || 0)
        });
    }

    /** Sends one change; `applied` takes over the answer before the owner hears of it. */
    function save(send, fallback, applied) {
        if (root.busy || root.titleId.length === 0) return;
        const id = root.titleId;
        root.busy = true;
        send(function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                DesktopToasts.failure(response, fallback);
                return;
            }
            if (id === root.titleId) applied(helper.payload(response) || {});
            root.changed();
        });
    }

    function markWatched(watched) {
        const path = "/api/activity/watched/" + root.kind + "/" + encodeURIComponent(root.titleId);
        root.save(function(done) { helper.put(path, { watched: watched }, done); },
                  "Could not update the watched state. Try again.",
                  function(data) {
                      root.watchedOverride = data.watched !== undefined ? data.watched === true : watched;
                  });
    }

    function setFavorite(favorite) {
        const path = "/api/user/movies/loved/" + encodeURIComponent(root.titleId);
        root.save(function(done) {
            if (favorite) helper.put(path, {}, done);
            else helper.remove(path, done);
        }, "Could not update Favorites. Try again.", function() {
            ++root.favoriteWrites;
            root.favorite = favorite;
            root.favoriteKnown = true;
            root.favoriteUnavailable = false;
        });
    }

    function removeFromCollection() {
        const path = "/api/movies/collections/" + encodeURIComponent(root.collectionId)
            + "/movies/" + encodeURIComponent(root.titleId);
        root.save(function(done) { helper.remove(path, done); },
                  "Could not remove the movie. Try again.", function() {});
    }

    function trigger(id) {
        if (id === "play") root.play();
        else if (id === "open") root.openDetails();
        else if (id === "watched" || id === "unwatched") root.markWatched(id === "watched");
        else if (id === "favorite" || id === "unfavorite") root.setFavorite(id === "favorite");
        else if (id === "addToCollection") {
            root.addToCollectionRequested({ publicId: root.titleId, title: root.title });
        }
        else if (id === "removeFromCollection") root.removeFromCollection();
        else if (id === "download" || id === "downloadPreset") downloadHelper.trigger(id);
        else if (id.indexOf("party") === 0) partyHelper.trigger(id);
        else root.extraTriggered(id);
    }

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopPartyActions {
        id: partyHelper
        api: root.api
        auth: root.auth
        router: root.router
        controller: root.controller
    }

    DownloadActions {
        id: downloadHelper
        api: root.api
        downloads: root.downloads
        videoId: root.video ? String(root.video.publicId) : ""
        title: root.downloadTitle()
        titleKind: root.kind
        titleId: root.titleId
    }

    DesktopMenu {
        id: menuPopup
        objectName: "videoMenu"
        width: 220
        model: root.entries
        onTriggered: function(id) { root.trigger(id); }
    }
}
