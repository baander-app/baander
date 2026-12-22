import QtQuick

/** What this device keeps of the pages of the signed-in account, such as a page's view and its column widths. */
QtObject {
    id: root
    property var auth: null
    property var settings: typeof desktopSettings !== "undefined" ? desktopSettings : null

    readonly property string account: root.auth && root.auth.publicId ? String(root.auth.publicId) : ""

    /** The value kept under `name`, or `fallback` when nothing is kept. */
    function recall(name, fallback) {
        const kept = root.settings ? String(root.settings.viewState(root.account, name)) : "";
        if (kept.length === 0) return fallback;
        try {
            return JSON.parse(kept);
        } catch (error) {
            return fallback;
        }
    }

    function remember(name, value) {
        if (root.settings) root.settings.setViewState(root.account, name, JSON.stringify(value));
    }
}
