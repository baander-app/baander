import QtQuick
import Baander.Desktop.Components

/**
 * The download requests that the page, the dialog and the menus share. This computer is one of the
 * account's devices and registers itself with its first download or preset.
 */
QtObject {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null
    property var devices: []
    /** This computer's public ID among the account's devices; empty while it is unknown or not registered. */
    property string deviceId: ""

    readonly property MusicApi http: MusicApi { api: root.api }

    function loadDevices(done) {
        root.http.get("/api/devices", {}, function(response) {
            if (root.http.ok(response)) {
                root.devices = root.http.arrayOf(root.http.payload(response));
                const own = root.devices.find(device => device.deviceId === root.downloads.deviceId);
                root.deviceId = own ? String(own.publicId) : "";
            }
            done(response);
        });
    }

    /** Calls `done` with this computer's public ID, registered when it is new, or with "" after a failure. */
    function withDevice(done) {
        if (root.deviceId.length > 0) {
            done(root.deviceId);
            return;
        }
        root.loadDevices(function(response) {
            if (root.deviceId.length > 0 || !root.http.ok(response)) {
                done(root.deviceId);
                return;
            }
            const device = { deviceId: root.downloads.deviceId, name: root.downloads.deviceName };
            root.http.post("/api/devices", device, function(registered) {
                // The answer carries no public ID.
                if (root.http.ok(registered)) root.loadDevices(() => done(root.deviceId));
                else done("");
            });
        });
    }

    function presetsPath(deviceId) {
        return "/api/devices/" + encodeURIComponent(deviceId) + "/download-presets";
    }

    /**
     * Creates a download from `request`, which names the video, the device and either `selection` or
     * `presetId`. `title` holds `title`, `titleKind` and `titleId`.
     */
    function create(request, title, done) {
        const body = Object.assign({
            requestId: DesktopUuid.create(),
            device: root.downloads.deviceCapabilities()
        }, request);
        root.http.post("/api/downloads", body, function(response) {
            if (root.http.ok(response)) {
                const row = root.http.payload(response);
                if (title.title) root.downloads.rememberTitle(String(row.id), title);
                const name = title.title ? "“" + title.title + "”" : "The download";
                if (root.fetchable(row)) root.downloads.startTransfer(row, {});
                else DesktopToasts.success(name + " is being prepared. Open Downloads to save the file.");
            } else if (response.errorReason === "unknown_device") {
                root.deviceId = "";
            }
            done(response);
        });
    }

    /** Shows why a request failed, unless its account has signed out since. */
    function report(response, fallback) {
        if (response.errorCode !== "session_changed") DesktopToasts.error(DownloadText.failure(response, fallback));
    }

    /** Whether the server has a file of this computer's download ready to fetch. */
    function fetchable(row) {
        return row.device === root.deviceId && (row.state === "ready" || row.state === "fetched")
            && !!row.transferUrl && !!row.sha256 && !!row.video;
    }
}
