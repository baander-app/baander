import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The action menu of one movie or episode: play or resume, start over, details, party entries, watched,
 * downloads, its title for the clipboard, and for a movie Favorites and collections. Cards, list rows and detail pages place one
 * and open it with `openAt()`. `changed` follows every saved change, so the owner can read its data
 * again.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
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
    property int submenuWidth: DesktopTheme.scaled(200)

    /** Reads whether a movie is a favorite from the start, and not only once the menu has been opened. */
    property bool showsFavorite: false

    readonly property var favoriteState: {
        const state = favoriteRead.value;
        return state && state.publicId === root.titleId ? state.favorite : null;
    }
    readonly property bool favorite: root.favoriteState === true
    readonly property bool favoriteKnown: typeof root.favoriteState === "boolean"
    readonly property bool favoriteUnavailable: !root.favoriteKnown && favoriteRead.errorMessage.length > 0
    readonly property alias busy: actions.busy

    readonly property string titleId: String((root.item && (root.item.titleId || root.item.publicId)) || "")
    readonly property string title: String((root.item && (root.item.title || root.item.displayName)) || "Untitled")
    /** The file a party plays; empty when the title has no default one. */
    readonly property string defaultVideoId: String((root.item && (root.item.videoId || root.item.defaultVideoPublicId)) || "")
    readonly property var video: root.findVideo()
    readonly property bool playable: root.video !== null && !root.video.unavailableText
    readonly property bool resumable: root.video !== null
        && (root.video.resumes === true || (root.videoId === "" && root.item.resumes === true))
    readonly property bool watchedKnown: !!root.item && typeof root.item.watched === "boolean"
    readonly property bool isWatched: !!root.item && root.item.watched === true
    readonly property var entries: root.buildEntries()

    /** Made when it first opens. */
    readonly property var menu: menuLoader.item
    readonly property alias party: partyHelper
    readonly property alias download: downloadHelper

    signal changed()
    signal detailsOpened()
    signal addToCollectionRequested(var movie)
    signal extraTriggered(string id)

    function findVideo() {
        if (!root.item) return null;
        if (root.item.videoId) {
            return { publicId: root.defaultVideoId, positionSeconds: root.item.positionSeconds, resumes: root.item.resumes };
        }
        const videos = root.item.videos || [];
        const byId = id => videos.find(video => video.publicId === id) || null;
        return byId(root.videoId) || byId(root.item.playsVideoId);
    }

    function buildEntries() {
        const writable = root.titleId.length > 0 && !root.busy;
        const list = [{ id: "play", label: root.resumable ? "Resume" : "Play", icon: "play",
                        enabled: root.playable }];
        if (root.resumable) list.push({ id: "startOver", label: "Start over", enabled: root.playable });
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
        const copyTitle = { id: "copyTitle", label: "Copy title" };
        if (root.kind !== "movie") return list.concat([copyTitle]);
        list.push({ id: root.favorite ? "unfavorite" : "favorite",
                    label: root.favoriteUnavailable ? "Favorite status unavailable"
                        : (root.favorite ? "Remove from Favorites" : "Add to Favorites"),
                    icon: "favorites", enabled: writable && root.favoriteKnown });
        list.push({ id: "addToCollection", label: "Add to collection", enabled: writable });
        list.push(copyTitle);
        if (root.collectionId.length > 0) {
            list.push({ id: "removeFromCollection", label: "Remove from this collection", icon: "trash",
                        danger: true, enabled: writable });
        }
        return list;
    }

    /** Opens the menu at a point of `source`, or closes it when it is open. */
    function openAt(source, x, y) {
        menuLoader.active = true;
        if (root.menu.opened) {
            root.menu.close();
            return;
        }
        const point = root.mapFromItem(source, x, y);
        if (root.kind === "episode") {
            partyHelper.prepare("episode", root.titleId, root.video === null, root.defaultVideoId);
        } else {
            partyHelper.prepare("video", root.defaultVideoId, false);
            root.showsFavorite = true;
        }
        downloadHelper.prepare();
        root.menu.showAt(point.x, point.y);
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

    /** The core changes the title wherever it is shown, once the server has saved the change. */
    function save(name, parameters) {
        if (root.busy || root.titleId.length === 0) return;
        actions.call(name, parameters, answer => {
            if (answer.ok) root.changed();
            else DesktopToasts.refused(answer);
        });
    }

    function markWatched(watched) {
        root.save("viewing.setWatched", { kind: root.kind, publicId: root.titleId, watched: watched });
    }

    function setFavorite(favorite) {
        root.save("favorites.set", { kind: "movie", publicId: root.titleId, favorite: favorite });
    }

    function removeFromCollection() {
        root.save("movies.removeFromCollection", { collectionId: root.collectionId, movieId: root.titleId });
    }

    function trigger(id) {
        if (id === "play") root.play();
        else if (id === "startOver") root.playFrom(0);
        else if (id === "open") root.openDetails();
        else if (id === "watched" || id === "unwatched") root.markWatched(id === "watched");
        else if (id === "favorite" || id === "unfavorite") root.setFavorite(id === "favorite");
        else if (id === "addToCollection") {
            root.addToCollectionRequested({ publicId: root.titleId, title: root.title });
        }
        else if (id === "copyTitle") DesktopClipboard.copy(root.title);
        else if (id === "removeFromCollection") root.removeFromCollection();
        else if (id === "download" || id === "downloadPreset") downloadHelper.trigger(id);
        else if (id.indexOf("party") === 0) partyHelper.trigger(id);
        else root.extraTriggered(id);
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: favoriteRead
        client: root.client
        name: "favorites.state"
        parameters: ({ kind: "movie", publicId: root.titleId })
        active: root.showsFavorite && root.kind === "movie" && root.titleId.length > 0
        held: actions.busy
    }

    DesktopPartyActions {
        id: partyHelper
        client: root.client
        router: root.router
        controller: root.controller
    }

    DownloadActions {
        id: downloadHelper
        client: root.client
        downloads: root.downloads
        videoId: root.video ? String(root.video.publicId) : ""
        title: String((root.item && root.item.fileName) || root.title)
        titleKind: root.kind
        titleId: root.titleId
    }

    Loader {
        id: menuLoader
        active: false
        sourceComponent: DesktopMenu {
            objectName: "videoMenu"
            accessibleName: root.title
            submenuWidth: root.submenuWidth
            model: root.entries
            onTriggered: function(id) { root.trigger(id); }
        }
    }
}
