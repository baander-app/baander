import QtQuick
import Baander.Desktop.Components

/**
 * The download entries of one title's menu and the dialog they open: every choice, or one step with
 * the default preset. A preset the server refuses opens the dialog with the server's reason.
 */
Item {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null
    property string videoId: ""
    property string title: ""
    /** `movie`, `episode` or `extra`. */
    property string titleKind: ""
    property string titleId: ""

    property var defaultPreset: null
    property bool starting: false
    property var dialog: null

    readonly property bool available: root.downloads !== null && root.videoId.length > 0
    /** In `DesktopMenu`'s format; pass a chosen id to `trigger()`. */
    readonly property var entries: {
        if (!root.available) return [];
        const list = [{ id: "download", label: "Download…" }];
        if (root.defaultPreset) {
            list.push({ id: "downloadPreset", label: "Download with " + root.defaultPreset.name, enabled: !root.starting });
        }
        return list;
    }

    /** Reads the default preset; call it when the menu opens. */
    function prepare() {
        if (!root.available) return;
        const read = function() {
            if (client.deviceId.length === 0) {
                root.defaultPreset = null;
                return;
            }
            client.http.get(client.presetsPath(client.deviceId), {}, function(response) {
                if (!client.http.ok(response)) return;
                const presets = client.http.arrayOf(client.http.payload(response));
                root.defaultPreset = presets.find(preset => preset.isDefault === true) || null;
            });
        };
        if (client.deviceId.length > 0) read();
        else client.loadDevices(read);
    }

    function trigger(id) {
        if (id === "download") root.openDialog(root.target(), "");
        else if (id === "downloadPreset") root.startPreset(root.defaultPreset);
    }

    /** `reason` is the server's code when it refused an earlier attempt, else empty. */
    function openDialog(target, reason) {
        if (!root.dialog) root.dialog = dialogComponent.createObject(root);
        root.dialog.openFor(target, reason);
    }

    function target() {
        return { videoId: root.videoId, title: root.title, titleKind: root.titleKind, titleId: root.titleId };
    }

    function startPreset(preset) {
        if (root.starting || !preset) return;
        root.starting = true;
        const target = root.target();
        client.create({ video: target.videoId, deviceId: client.deviceId, presetId: preset.id }, target, function(response) {
            root.starting = false;
            if (client.http.ok(response)) return;
            if (response.status === 409) root.openDialog(target, response.errorReason || "active_limit");
            else client.report(response, "Could not start the download. Try again.");
        });
    }

    DownloadRequests {
        id: client
        api: root.api
        downloads: root.downloads
    }

    Component {
        id: dialogComponent
        DownloadDialog {
            requests: client
        }
    }
}
