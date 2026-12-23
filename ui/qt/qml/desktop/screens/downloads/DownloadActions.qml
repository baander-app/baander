import QtQuick
import Baander.Desktop.Components

/**
 * The download entries of one title's menu and the dialog they open: every choice, or one step with
 * the default preset. A preset the server refuses opens the dialog with the server's reason.
 */
Item {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    /** The files of this computer; without them there is nothing to offer. */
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
        actions.call("downloads.presets", {}, function(answer) {
            if (answer.ok) root.defaultPreset = answer.value.value.defaultPreset;
        });
    }

    function trigger(id) {
        if (id === "download") root.openDialog(root.target(), "");
        else if (id === "downloadPreset") root.startPreset(root.defaultPreset);
    }

    /** `problem` says why the server refused an earlier attempt, else it is empty. */
    function openDialog(target, problem) {
        if (!root.dialog) root.dialog = dialogComponent.createObject(root);
        root.dialog.openFor(target, problem);
    }

    function target() {
        return { videoId: root.videoId, title: root.title, titleKind: root.titleKind, titleId: root.titleId };
    }

    function startPreset(preset) {
        if (root.starting || !preset) return;
        root.starting = true;
        const target = root.target();
        actions.call("downloads.create", {
            video: target.videoId, presetId: preset.id, title: target.title, titleKind: target.titleKind, titleId: target.titleId
        }, function(answer) {
            root.starting = false;
            if (answer.ok && answer.value.message.length > 0) DesktopToasts.show(answer.value.message, answer.value.problem ? "error" : "success");
            else if (answer.ok) return;
            else if (answer.status === 409) root.openDialog(target, answer.error);
            else DesktopToasts.refused(answer);
        });
    }

    ClientActions {
        id: actions
        client: root.client
    }

    Component {
        id: dialogComponent
        DownloadDialog { client: root.client }
    }
}
