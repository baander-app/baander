pragma Singleton
import QtQuick

/**
 * The item in the Details tab of the shell's context panel. The desktop shell assigns itself as
 * `host`; while no shell exists the calls do nothing. `kind` is `album`, `artist`, `song` or `movie`.
 *
 * `saved` announces that an administrator has changed an item there. `item` holds `publicId` and the new values, and
 * may leave out unchanged ones; a page that shows the item merges them.
 */
QtObject {
    id: root
    property var host: null

    signal saved(string kind, var item)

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
