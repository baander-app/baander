pragma Singleton
import QtQuick

/**
 * The item in the Details tab of the shell's context panel. The desktop shell assigns itself as
 * `host`; while no shell exists the calls do nothing. `kind` is `album`, `artist`, `song` or `movie`.
 */
QtObject {
    id: root
    property var host: null

    /** Opens the panel on the item, for an action that asks for its details. */
    function select(kind, publicId) {
        if (root.host) root.host.selectItem(kind, publicId);
    }

    /** Changes the item and leaves the panel as it is, for browsing. */
    function follow(kind, publicId) {
        if (root.host) root.host.followItem(kind, publicId);
    }
}
