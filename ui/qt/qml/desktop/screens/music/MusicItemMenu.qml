import QtQuick

/**
 * The `DesktopItemContextMenu` of a card or row, made the first time it opens or plays: with its dialogs it takes ten
 * times as long to make as the rest of the card. `item` is that menu, null until then.
 */
Loader {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null

    /** Waits for the answer to an entry, which goes with the menu. */
    readonly property bool busy: root.item !== null && root.item.busy

    anchors.fill: parent
    active: false

    function openFor(x, y, kind, item) { root.made().openFor(x, y, kind, item); }
    /** For the row of `area`, a `MusicItemArea`: about all selected songs when it is one of several. */
    function openForRow(x, y, item, area) {
        if (area.marked && area.selection.several) root.made().openForSelection(x, y, area.selection);
        else root.openFor(x, y, "song", item);
    }
    function play(kind, item) { root.made().play(kind, item); }

    function made() {
        root.active = true;
        return root.item;
    }

    sourceComponent: DesktopItemContextMenu {
        client: root.client
        controller: root.controller
        router: root.router
        auth: root.auth
    }
}
