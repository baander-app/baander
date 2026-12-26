pragma Singleton
import QtQuick

/**
 * The item in the Details tab of the shell's context panel. The desktop shell assigns itself as
 * `host`; while no shell exists the calls do nothing. `kind` is `album`, `artist`, `song` or `movie`.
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

    signal saved(string kind)

    /** Whether the Details tab holds the item, for a card or row to mark itself as selected. */
    function shows(kind, publicId) {
        const details = root.host && root.host.contextPanel ? root.host.contextPanel.details : null;
        return details !== null && publicId.length > 0 && details.kind === kind && details.publicId === publicId;
    }

    /** Opens the panel on the item, for an action that asks for its details. */
    function select(kind, publicId) {
        if (root.host) root.host.selectItem(kind, publicId);
    }

    /** Changes the item and leaves the panel as it is, for browsing. */
    function follow(kind, publicId) {
        if (root.host) root.host.followItem(kind, publicId);
    }

    /** Opens the panel on the form that edits an album, artist or song. Only an administrator gets the form. */
    function edit(kind, publicId) {
        if (root.host) root.host.editItem(kind, publicId);
    }
}
