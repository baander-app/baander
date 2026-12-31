pragma Singleton
import QtQuick

/**
 * The item in the Details tab of the shell's context panel. The desktop shell assigns itself as
 * `host`; while no shell exists the calls do nothing. `kind` is `album`, `artist`, `song`, `movie`, `audiobook`,
 * `podcastShow`, `podcastEpisode`, `issue` or `book`.
 *
 * `saved` announces that an administrator has changed an item of this kind there. A page that shows such items reads
 * them again.
 */
QtObject {
    id: root
    property var host: null
    /** The bar for several selected songs at the bottom of the page, which nothing covers while it is in sight. */
    property Item bar: null
    readonly property bool barShown: root.bar !== null && root.bar.visible
    /** The click that chose the item: the page's `path`, the `place` of the card or row on it, and the `item`. */
    property var clicked: null

    signal saved(string kind)

    /**
     * Whether a card or row marks itself as selected: the Details tab holds its item, and no other card or row of the
     * page was clicked for it. `place` names the card on its page. One whose click selects another item than its own,
     * such as the album of a song, is not `own` and is marked by its click alone.
     */
    function shows(kind, publicId, place, own = true) {
        const details = root.host && root.host.contextPanel ? root.host.contextPanel.details : null;
        if (details === null || publicId.length === 0 || details.kind !== kind || details.publicId !== publicId) return false;
        const clicked = root.clicked;
        return clicked !== null && clicked.item === kind + ":" + publicId && clicked.path === root.path() ? clicked.place === place : own;
    }

    /** Whether no other card or row was clicked since this one, and nothing else was chosen. */
    function isLastClick(kind, publicId, place) {
        return root.clicked !== null && root.clicked.item === kind + ":" + publicId && root.clicked.place === place;
    }

    function path() {
        return root.host && root.host.router ? root.host.router.path : "";
    }

    /** A choice without a click, such as opening the item's page, leaves the mark on the card clicked for the same item. */
    function remember(kind, publicId, place) {
        const item = kind + ":" + publicId;
        if (place.length > 0) root.clicked = { item: item, path: root.path(), place: place };
        else if (root.clicked !== null && root.clicked.item !== item) root.clicked = null;
    }

    /** Opens the panel on the item, for an action that asks for its details. A clicked card or row gives its `place`. */
    function select(kind, publicId, place = "") {
        root.remember(kind, publicId, place);
        if (root.host) root.host.selectItem(kind, publicId);
    }

    /** Changes the item and leaves the panel as it is, for browsing. */
    function follow(kind, publicId, place = "") {
        root.remember(kind, publicId, place);
        if (root.host) root.host.followItem(kind, publicId);
    }

    /** Opens the panel on the form that edits an album, artist or song. Only an administrator gets the form. */
    function edit(kind, publicId) {
        if (root.host) root.host.editItem(kind, publicId);
    }
}
