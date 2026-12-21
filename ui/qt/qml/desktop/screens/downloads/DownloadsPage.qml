import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Desktop downloads management over the public download API: device list, download list,
 * cancel, retry, choices with reasons, estimates and starting a download. Local file transfer,
 * fetch confirmation, device presets and offline playback are not implemented on master yet
 * and are shown as unavailable instead of being faked.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "downloads"

    property var devices: []
    property string devicesState: "idle"
    property string devicesError: ""
    property string selectedDeviceId: ""
    property var downloads: []
    property string downloadsState: "idle"
    property string downloadsError: ""
    property string actionError: ""
    property string lastErrorReason: ""
    property string notice: ""
    property string pendingAction: ""

    property string videoId: ""
    property var deviceCapabilities: ({
        containers: ["mp4", "matroska"],
        videoCodecs: ["h264", "hevc", "av1", "vvc"],
        audioCodecs: ["aac", "ac3", "eac3", "flac", "opus", "mp3"],
        maxWidth: 3840,
        maxHeight: 2160,
        maxAudioChannels: 8,
        maxBitDepth: 10,
        pixelFormats: ["yuv420p", "yuv420p10le", "p010"],
        tenBitVideoCodecs: ["hevc", "av1", "vvc"],
        pqVideoCodecs: ["hevc", "av1", "vvc"],
        hlgVideoCodecs: ["hevc", "av1", "vvc"],
        dolbyVisionProfiles: [5, 7, 8],
        hdrDisplay: true,
        screenClass: "desktop"
    })

    property string choicesState: "idle"
    property string choicesError: ""
    property string choicesErrorReason: ""
    property var choices: null

    property bool choiceOriginal: false
    property string selectedResolution: ""
    property string selectedCodec: ""
    property string selectedRateMode: ""
    property string rateValueText: "3"
    property var selectedAudioStreams: []
    property bool keepHdr: false
    property string selectionError: ""

    property string estimateState: "idle"
    property string estimateError: ""
    property string estimateErrorReason: ""
    property var estimate: null
    property string estimateId: ""

    property int devicesGeneration: 0
    property int downloadsGeneration: 0
    property int choicesGeneration: 0
    property int estimateGeneration: 0

    readonly property var deviceOptions: {
        const list = [{ label: "All devices", value: "" }];
        for (let i = 0; i < root.devices.length; ++i) {
            const device = root.devices[i];
            if (!device || !device.publicId) continue;
            const name = String(device.name || device.publicId);
            list.push({ label: name, value: String(device.publicId) });
        }
        return list;
    }
    readonly property bool hasSelectedDevice: root.selectedDeviceId.length > 0
    readonly property string selectedDeviceName: {
        for (let i = 0; i < root.devices.length; ++i) {
            const device = root.devices[i];
            if (device && String(device.publicId || "") === root.selectedDeviceId) {
                return String(device.name || device.publicId);
            }
        }
        return "";
    }

    readonly property var resolutionChoices: root.choices && Array.isArray(root.choices.resolutions)
        ? root.choices.resolutions : []
    readonly property var codecChoices: root.choices && Array.isArray(root.choices.codecs)
        ? root.choices.codecs : []
    readonly property var audioTrackChoices: root.choices && Array.isArray(root.choices.audioTracks)
        ? root.choices.audioTracks : []
    readonly property var subtitleTrackChoices: root.choices && Array.isArray(root.choices.subtitleTracks)
        ? root.choices.subtitleTracks : []
    readonly property var activeRateModes: root.computeActiveRateModes()
    readonly property var selectedCodecEntry: root.findCodec(root.selectedCodec)

    readonly property alias header: header
    readonly property alias deviceSelector: deviceSelector
    readonly property alias downloadsSpinner: loadingSpinner
    readonly property alias downloadsErrorState: downloadsErrorState
    readonly property alias downloadsEmptyState: downloadsEmptyState
    readonly property alias downloadsRepeater: downloadsRepeater
    readonly property alias videoInput: videoInput
    readonly property alias loadChoicesButton: loadChoicesButton
    readonly property alias choicesErrorState: choicesErrorState
    readonly property alias resolutionRepeater: resolutionRepeater
    readonly property alias codecRepeater: codecRepeater
    readonly property alias audioTracksRepeater: audioTracksRepeater
    readonly property alias rateModeRepeater: rateModeRepeater
    readonly property alias estimateButton: estimateButton
    readonly property alias startButton: startButton
    readonly property alias estimateCard: estimateCard
    readonly property alias estimatePollTimer: estimatePollTimer
    readonly property alias unavailableCard: unavailableCard

    function focusInitial() { root.forceActiveFocus(); }

    function uuid() {
        const template = "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx";
        return template.replace(/[xy]/g, function(c) {
            const r = Math.floor(Math.random() * 16);
            const v = c === "x" ? r : ((r & 0x3) | 0x8);
            return v.toString(16);
        });
    }

    function responseError(response) {
        const reason = response && response.errorReason ? String(response.errorReason) : "";
        root.lastErrorReason = reason;
        if (reason.length > 0) return root.errorReasonText(reason);
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.status === 0) return "The server cannot be reached.";
        if (response && response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function errorReasonText(reason) {
        const choiceText = root.reasonText(reason);
        if (choiceText.length > 0 && choiceText !== String(reason)) return choiceText;
        const downloadText = root.downloadReasonText(reason);
        if (downloadText.length > 0) return downloadText;
        return String(reason);
    }

    function reasonText(reason) {
        switch (String(reason || "")) {
        case "above_source": return "Above the source size, or HDR from an SDR source";
        case "server_cannot_encode": return "No qualified download encoder covers this choice";
        case "device_cannot_decode": return "This device cannot decode it";
        case "quality_policy": return "The quality policy refuses this choice";
        case "user_cap": return "The member's download cap allows no higher choice";
        case "disc_title": return "Disc titles are only offered converted";
        case "dolby_vision_profile": return "No worker can convert this Dolby Vision profile";
        case "downloads_disabled": return "Downloads are disabled for this member";
        case "no_download_slots": return "The server prepares no downloads, so only the Original is offered";
        default: return reason ? String(reason) : "";
        }
    }

    function downloadReasonText(reason) {
        switch (String(reason || "")) {
        case "slot": return "Waiting for a download slot";
        case "storage": return "Waiting for download storage";
        case "live_playback": return "Paused for live playback";
        case "estimate": return "Paused while an estimate runs";
        case "source_unavailable": return "Source unavailable";
        case "source_changed": return "Source changed";
        case "encoder_unavailable": return "Encoder unavailable";
        case "server_storage_full": return "Server download storage is full";
        case "encode_failed": return "Encode failed";
        case "run_time_exceeded": return "Encode exceeded its time limit";
        case "target_exceeded": return "Target size exceeded";
        case "member": return "Cancelled by member";
        case "permission_revoked": return "Download permission revoked";
        case "access_revoked": return "Library access revoked";
        case "account_departed": return "Account departed";
        case "admin": return "Cancelled by an administrator";
        case "not_retryable": return "This download cannot be retried";
        case "active_limit": return "The active download limit has been reached";
        case "unknown_device": return "The selected device is not registered";
        default: return "";
        }
    }

    function stateLabel(state) {
        switch (String(state || "")) {
        case "queued": return "Queued";
        case "preparing": return "Preparing";
        case "paused": return "Paused";
        case "ready": return "Ready";
        case "fetched": return "Fetched";
        case "expired": return "Expired";
        case "failed": return "Failed";
        case "cancelled": return "Cancelled";
        case "released": return "Released";
        default: return state ? String(state) : "Unknown";
        }
    }

    function stateVariant(state) {
        switch (String(state || "")) {
        case "ready": case "fetched": return "success";
        case "failed": case "expired": return "danger";
        case "queued": case "preparing": return "info";
        case "paused": return "warning";
        case "cancelled": case "released": return "default";
        default: return "outline";
        }
    }

    function formatBytes(bytes) {
        const value = Number(bytes);
        if (!isFinite(value) || value < 0) return "";
        const units = ["B", "KiB", "MiB", "GiB", "TiB"];
        let size = value;
        let unit = 0;
        while (size >= 1024 && unit < units.length - 1) {
            size /= 1024;
            unit += 1;
        }
        if (unit === 0) return Math.round(size) + " B";
        return (size >= 10 ? size.toFixed(1) : size.toFixed(2)) + " " + units[unit];
    }

    function formatRateMode(mode) {
        switch (String(mode || "")) {
        case "quality": return "Quality level";
        case "bitrate": return "Average bitrate";
        case "size": return "Target size";
        default: return mode ? String(mode) : "";
        }
    }

    function rateDefault(mode) {
        switch (String(mode || "")) {
        case "quality": return "3";
        case "bitrate": return "5000000";
        case "size": return "1073741824";
        default: return "";
        }
    }

    function formatSelection(selection) {
        if (!selection) return "";
        if (selection.original === true) return "Original";
        const parts = [];
        if (selection.resolution) parts.push(String(selection.resolution));
        if (selection.videoCodec) parts.push(String(selection.videoCodec).toUpperCase());
        if (selection.rateMode) {
            if (selection.rateMode === "bitrate" && selection.rateValue !== null && selection.rateValue !== undefined) {
                parts.push("bitrate " + String(selection.rateValue));
            } else if (selection.rateMode === "size" && selection.rateValue !== null && selection.rateValue !== undefined) {
                parts.push("size " + root.formatBytes(selection.rateValue));
            } else if (selection.rateMode === "quality" && selection.rateValue !== null && selection.rateValue !== undefined) {
                parts.push("quality " + String(selection.rateValue));
            } else {
                parts.push(String(selection.rateMode));
            }
        }
        if (selection.keepHdr === true) parts.push("HDR");
        return parts.join(" · ");
    }

    function formatEstimateSummary(estimateValue) {
        if (!estimateValue) return "";
        const parts = [];
        if (estimateValue.model) parts.push(String(estimateValue.model));
        if (estimateValue.meanScore !== undefined && estimateValue.meanScore !== null) {
            parts.push("mean " + Number(estimateValue.meanScore).toFixed(1));
        }
        if (estimateValue.lowScore !== undefined && estimateValue.lowScore !== null) {
            parts.push("5th pct " + Number(estimateValue.lowScore).toFixed(1));
        }
        if (estimateValue.samples !== undefined && estimateValue.samples !== null) {
            parts.push(String(estimateValue.samples) + " samples");
        }
        if (estimateValue.basis) parts.push(String(estimateValue.basis));
        return parts.join(" · ");
    }

    function payloadArray(response) {
        if (!response || response.ok !== true) return [];
        const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
        return Array.isArray(payload) ? payload : [];
    }

    function payloadObject(response) {
        if (!response || response.ok !== true) return null;
        const payload = response.data && response.data.data !== undefined ? response.data.data : response.data;
        return payload && typeof payload === "object" && !Array.isArray(payload) ? payload : null;
    }

    function loadDevices() {
        if (!root.api) {
            root.devicesState = "error";
            root.devicesError = "The desktop API bridge is not connected.";
            return;
        }
        root.devicesGeneration += 1;
        const generation = root.devicesGeneration;
        root.devicesState = "loading";
        root.devicesError = "";
        root.api.get("/api/devices", function(response) {
            if (generation !== root.devicesGeneration) return;
            if (!response || response.ok !== true) {
                root.devicesState = "error";
                root.devicesError = root.responseError(response);
                return;
            }
            root.devices = root.payloadArray(response);
            root.devicesState = "ready";
            if (root.selectedDeviceId.length > 0) {
                let found = false;
                for (let i = 0; i < root.devices.length; ++i) {
                    if (root.devices[i] && String(root.devices[i].publicId || "") === root.selectedDeviceId) {
                        found = true;
                        break;
                    }
                }
                if (!found) root.selectedDeviceId = "";
            }
        });
    }

    function loadDownloads(silent) {
        if (!root.api) {
            root.downloadsState = "error";
            root.downloadsError = "The desktop API bridge is not connected.";
            return;
        }
        root.downloadsGeneration += 1;
        const generation = root.downloadsGeneration;
        if (silent !== true) {
            root.downloadsState = "loading";
            root.downloadsError = "";
        }
        const callback = function(response) {
            if (generation !== root.downloadsGeneration) return;
            if (!response || response.ok !== true) {
                root.downloadsState = "error";
                root.downloadsError = root.responseError(response);
                return;
            }
            root.downloads = root.payloadArray(response);
            root.downloadsState = "ready";
            root.downloadsError = "";
        };
        if (root.selectedDeviceId.length > 0 && typeof root.api.getWithQuery === "function") {
            root.api.getWithQuery("/api/downloads", { device: root.selectedDeviceId }, callback);
        } else if (root.selectedDeviceId.length > 0) {
            root.api.get("/api/downloads?device=" + encodeURIComponent(root.selectedDeviceId), callback);
        } else {
            root.api.get("/api/downloads", callback);
        }
    }

    function loadAll() {
        root.actionError = "";
        root.loadDevices();
        root.loadDownloads(false);
    }

    function selectDevice(deviceId) {
        const next = String(deviceId || "");
        if (root.selectedDeviceId === next) return;
        root.selectedDeviceId = next;
        root.loadDownloads(false);
    }

    function updateDownload(download) {
        if (!download || !download.id) return;
        const next = [];
        let found = false;
        for (let i = 0; i < root.downloads.length; ++i) {
            const item = root.downloads[i];
            if (item && String(item.id || "") === String(download.id)) {
                next.push(download);
                found = true;
            } else if (item) {
                next.push(item);
            }
        }
        if (!found) next.unshift(download);
        root.downloads = next;
    }

    function cancelDownload(downloadId) {
        const id = typeof downloadId === "string"
            ? downloadId : (downloadId && downloadId.id ? String(downloadId.id) : "");
        if (id.length === 0 || root.pendingAction.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingAction = "cancel:" + id;
        const callback = function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not cancel the download: " + root.responseError(response);
                return;
            }
            const updated = root.payloadObject(response);
            if (updated) root.updateDownload(updated);
            else root.loadDownloads(true);
            root.notice = "Download cancelled.";
        };
        if (typeof root.api.remove === "function") root.api.remove("/api/downloads/" + encodeURIComponent(id), {}, callback);
        else if (typeof root.api.del === "function") root.api.del("/api/downloads/" + encodeURIComponent(id), {}, callback);
        else {
            root.pendingAction = "";
            root.actionError = "The desktop API bridge does not support DELETE requests.";
        }
    }

    function retryDownload(downloadId) {
        const id = typeof downloadId === "string"
            ? downloadId : (downloadId && downloadId.id ? String(downloadId.id) : "");
        if (id.length === 0 || root.pendingAction.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingAction = "retry:" + id;
        root.api.post("/api/downloads/" + encodeURIComponent(id) + "/retry", {}, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not retry the download: " + root.responseError(response);
                return;
            }
            const updated = root.payloadObject(response);
            if (updated) root.updateDownload(updated);
            else root.loadDownloads(true);
            root.notice = "Download queued again.";
        });
    }

    function findCodec(codecId) {
        for (let i = 0; i < root.codecChoices.length; ++i) {
            const codec = root.codecChoices[i];
            if (codec && String(codec.codec || "") === String(codecId || "")) return codec;
        }
        return null;
    }

    function rateModesForCodec(codec) {
        if (!codec) return [];
        if (root.keepHdr === true && codec.hdr && codec.hdr.available === true && Array.isArray(codec.hdr.rateModes)) {
            return codec.hdr.rateModes;
        }
        return Array.isArray(codec.rateModes) ? codec.rateModes : [];
    }

    function computeActiveRateModes() {
        return root.rateModesForCodec(root.selectedCodecEntry);
    }

    function findRateMode(mode) {
        const modes = root.activeRateModes;
        for (let i = 0; i < modes.length; ++i) {
            if (modes[i] && String(modes[i].mode || "") === String(mode || "")) return modes[i];
        }
        return null;
    }

    function firstAvailableRateMode() {
        const modes = root.activeRateModes;
        for (let i = 0; i < modes.length; ++i) {
            if (modes[i] && modes[i].available === true) return String(modes[i].mode || "");
        }
        return "";
    }

    function resetSelection() {
        root.choiceOriginal = false;
        root.selectedResolution = "";
        root.selectedCodec = "";
        root.selectedRateMode = "";
        root.rateValueText = "3";
        root.selectedAudioStreams = [];
        root.keepHdr = false;
        root.selectionError = "";
    }

    function loadChoices() {
        const video = root.videoId.trim();
        if (video.length === 0) {
            root.choicesState = "error";
            root.choicesError = "Enter a video public ID first.";
            root.choicesErrorReason = "";
            return;
        }
        if (!root.api) {
            root.choicesState = "error";
            root.choicesError = "The desktop API bridge is not connected.";
            root.choicesErrorReason = "";
            return;
        }
        root.choicesGeneration += 1;
        const generation = root.choicesGeneration;
        root.choicesState = "loading";
        root.choicesError = "";
        root.choicesErrorReason = "";
        root.choices = null;
        root.resetSelection();
        root.estimate = null;
        root.estimateId = "";
        root.estimateState = "idle";
        root.estimateError = "";
        root.estimateErrorReason = "";
        root.actionError = "";
        root.notice = "";
        root.api.post("/api/downloads/choices", {
            video: video,
            device: root.deviceCapabilities
        }, function(response) {
            if (generation !== root.choicesGeneration) return;
            if (!response || response.ok !== true) {
                root.choicesState = "error";
                root.lastErrorReason = response && response.errorReason ? String(response.errorReason) : "";
                root.choicesErrorReason = root.lastErrorReason;
                root.choicesError = root.responseError(response);
                return;
            }
            const payload = root.payloadObject(response);
            if (!payload) {
                root.choicesState = "error";
                root.choicesError = "The choices answer was empty.";
                return;
            }
            root.choices = payload;
            root.choicesState = "ready";
            root.initializeSelection();
        });
    }

    function initializeSelection() {
        const list = root.resolutionChoices;
        let resolution = "";
        for (let i = 0; i < list.length; ++i) {
            if (list[i] && list[i].available === true) {
                resolution = String(list[i].id || "");
                break;
            }
        }
        const codecs = root.codecChoices;
        let codec = null;
        for (let j = 0; j < codecs.length; ++j) {
            if (codecs[j] && codecs[j].available === true) {
                codec = codecs[j];
                break;
            }
        }
        let rateMode = "";
        if (codec) {
            const modes = Array.isArray(codec.rateModes) ? codec.rateModes : [];
            for (let k = 0; k < modes.length; ++k) {
                if (modes[k] && modes[k].available === true) {
                    rateMode = String(modes[k].mode || "");
                    break;
                }
            }
        }
        const tracks = [];
        for (let t = 0; t < root.audioTrackChoices.length; ++t) {
            const track = root.audioTrackChoices[t];
            if (track && track.streamIndex !== undefined && track.streamIndex !== null) {
                tracks.push(Number(track.streamIndex));
            }
        }
        const originalAvailable = root.choices && root.choices.original && root.choices.original.available === true;
        root.choiceOriginal = originalAvailable;
        root.selectedResolution = resolution;
        root.selectedCodec = codec ? String(codec.codec || "") : "";
        root.selectedRateMode = rateMode;
        root.rateValueText = root.rateDefault(rateMode);
        root.selectedAudioStreams = tracks;
        root.keepHdr = false;
        root.selectionError = "";
    }

    function selectOriginal(enabled) {
        if (enabled === true) {
            if (!root.choices || !root.choices.original || root.choices.original.available !== true) {
                const reason = root.choices && root.choices.original ? root.choices.original.reason : "";
                root.selectionError = "Original is unavailable: " + root.reasonText(reason);
                return;
            }
            root.choiceOriginal = true;
            root.selectionError = "";
            return;
        }
        root.choiceOriginal = false;
        root.selectionError = "";
    }

    function selectResolution(resolutionId) {
        const id = String(resolutionId || "");
        const list = root.resolutionChoices;
        for (let i = 0; i < list.length; ++i) {
            if (list[i] && String(list[i].id || "") === id) {
                if (list[i].available !== true) {
                    root.selectionError = id + " is unavailable: " + root.reasonText(list[i].reason);
                    return;
                }
                root.choiceOriginal = false;
                root.selectedResolution = id;
                root.selectionError = "";
                return;
            }
        }
    }

    function selectCodec(codecName) {
        const name = String(codecName || "");
        const codec = root.findCodec(name);
        if (!codec) return;
        if (codec.available !== true) {
            root.selectionError = name.toUpperCase() + " is unavailable: " + root.reasonText(codec.reason);
            return;
        }
        root.choiceOriginal = false;
        root.selectedCodec = name;
        if (root.keepHdr === true && (!codec.hdr || codec.hdr.available !== true)) {
            root.keepHdr = false;
        }
        const modes = root.rateModesForCodec(codec);
        let nextMode = "";
        for (let i = 0; i < modes.length; ++i) {
            if (modes[i] && modes[i].available === true && String(modes[i].mode || "") === root.selectedRateMode) {
                nextMode = root.selectedRateMode;
                break;
            }
        }
        if (nextMode.length === 0) {
            for (let j = 0; j < modes.length; ++j) {
                if (modes[j] && modes[j].available === true) {
                    nextMode = String(modes[j].mode || "");
                    break;
                }
            }
        }
        if (nextMode !== root.selectedRateMode) {
            root.selectedRateMode = nextMode;
            root.rateValueText = root.rateDefault(nextMode);
        }
        root.selectionError = "";
    }

    function selectRateMode(mode) {
        const nextMode = String(mode || "");
        const entry = root.findRateMode(nextMode);
        if (!entry) return;
        if (entry.available !== true) {
            root.selectionError = root.formatRateMode(nextMode) + " is unavailable: " + root.reasonText(entry.reason);
            return;
        }
        root.choiceOriginal = false;
        root.selectedRateMode = nextMode;
        root.rateValueText = root.rateDefault(nextMode);
        root.selectionError = "";
    }

    function selectKeepHdr(enabled) {
        if (enabled === true) {
            const codec = root.selectedCodecEntry;
            if (!codec || !codec.hdr || codec.hdr.available !== true) {
                const reason = codec && codec.hdr ? codec.hdr.reason : "";
                root.selectionError = "Keeping HDR is unavailable: " + root.reasonText(reason);
                return;
            }
            root.choiceOriginal = false;
            root.keepHdr = true;
            const modes = root.rateModesForCodec(codec);
            let currentAvailable = false;
            for (let i = 0; i < modes.length; ++i) {
                if (modes[i] && String(modes[i].mode || "") === root.selectedRateMode && modes[i].available === true) {
                    currentAvailable = true;
                    break;
                }
            }
            if (!currentAvailable) {
                let nextMode = "";
                for (let j = 0; j < modes.length; ++j) {
                    if (modes[j] && modes[j].available === true) {
                        nextMode = String(modes[j].mode || "");
                        break;
                    }
                }
                root.selectedRateMode = nextMode;
                root.rateValueText = root.rateDefault(nextMode);
            }
            root.selectionError = "";
            return;
        }
        root.keepHdr = false;
        const codec = root.selectedCodecEntry;
        const modes = root.rateModesForCodec(codec);
        const exists = (function() {
            for (let i = 0; i < modes.length; ++i) {
                if (modes[i] && String(modes[i].mode || "") === root.selectedRateMode && modes[i].available === true) return true;
            }
            return false;
        })();
        if (!exists) {
            let nextMode = "";
            for (let j = 0; j < modes.length; ++j) {
                if (modes[j] && modes[j].available === true) {
                    nextMode = String(modes[j].mode || "");
                    break;
                }
            }
            root.selectedRateMode = nextMode;
            root.rateValueText = root.rateDefault(nextMode);
        }
        root.selectionError = "";
    }

    function toggleAudioStream(streamIndex, enabled) {
        const index = Number(streamIndex);
        const next = [];
        let found = false;
        for (let i = 0; i < root.selectedAudioStreams.length; ++i) {
            if (Number(root.selectedAudioStreams[i]) === index) found = true;
        }
        if (enabled === true) {
            if (!found) {
                for (let j = 0; j < root.selectedAudioStreams.length; ++j) next.push(Number(root.selectedAudioStreams[j]));
                next.push(index);
            } else {
                for (let j = 0; j < root.selectedAudioStreams.length; ++j) next.push(Number(root.selectedAudioStreams[j]));
            }
        } else {
            for (let j = 0; j < root.selectedAudioStreams.length; ++j) {
                if (Number(root.selectedAudioStreams[j]) !== index) next.push(Number(root.selectedAudioStreams[j]));
            }
        }
        root.selectedAudioStreams = next;
        if (root.selectedAudioStreams.length > 0) root.selectionError = "";
    }

    function buildSelection(validateOnly) {
        if (!root.choices) {
            root.selectionError = "Load the choices for a video first.";
            return null;
        }
        if (root.choiceOriginal) {
            return {
                original: true,
                resolution: null,
                videoCodec: null,
                rateMode: null,
                rateValue: null,
                audioStreams: [],
                keepHdr: false
            };
        }
        if (root.selectedResolution.length === 0) {
            root.selectionError = "Choose a resolution.";
            return null;
        }
        const resolution = root.resolutionChoices;
        let resolutionOk = false;
        for (let i = 0; i < resolution.length; ++i) {
            if (resolution[i] && String(resolution[i].id || "") === root.selectedResolution) {
                if (resolution[i].available !== true) {
                    root.selectionError = root.selectedResolution + " is unavailable: " + root.reasonText(resolution[i].reason);
                    return null;
                }
                resolutionOk = true;
                break;
            }
        }
        if (!resolutionOk) {
            root.selectionError = "Choose an available resolution.";
            return null;
        }
        const codec = root.findCodec(root.selectedCodec);
        if (!codec || codec.available !== true) {
            root.selectionError = "Choose an available video codec.";
            return null;
        }
        const mode = root.findRateMode(root.selectedRateMode);
        if (!mode || mode.available !== true) {
            root.selectionError = "Choose an available rate mode.";
            return null;
        }
        const rate = parseInt(root.rateValueText, 10);
        if (!isFinite(rate) || rate <= 0) {
            root.selectionError = "Enter a positive rate value.";
            return null;
        }
        if (root.selectedRateMode === "quality" && (rate < 1 || rate > 5)) {
            root.selectionError = "A quality level is from 1 to 5.";
            return null;
        }
        if (root.audioTrackChoices.length > 0 && root.selectedAudioStreams.length === 0) {
            root.selectionError = "Choose at least one audio track.";
            return null;
        }
        root.selectionError = "";
        return {
            original: false,
            resolution: root.selectedResolution,
            videoCodec: root.selectedCodec,
            rateMode: root.selectedRateMode,
            rateValue: rate,
            audioStreams: root.selectedAudioStreams.slice(),
            keepHdr: root.keepHdr === true
        };
    }

    function requestEstimate() {
        if (root.estimateState === "loading") return;
        if (!root.api) {
            root.estimateState = "error";
            root.estimateError = "The desktop API bridge is not connected.";
            return;
        }
        const selection = root.buildSelection(false);
        if (!selection) return;
        const video = root.videoId.trim();
        if (video.length === 0) {
            root.estimateState = "error";
            root.estimateError = "Enter a video public ID first.";
            return;
        }
        root.estimateGeneration += 1;
        const generation = root.estimateGeneration;
        root.estimatePollTimer.stop();
        root.estimateState = "loading";
        root.estimateError = "";
        root.estimateErrorReason = "";
        root.estimate = null;
        root.estimateId = "";
        root.estimate = null;
        root.api.post("/api/downloads/estimates", {
            video: video,
            device: root.deviceCapabilities,
            selection: selection
        }, function(response) {
            if (generation !== root.estimateGeneration) return;
            if (!response || response.ok !== true) {
                root.estimateState = "error";
                root.lastErrorReason = response && response.errorReason ? String(response.errorReason) : "";
                root.estimateErrorReason = root.lastErrorReason;
                root.estimateError = root.responseError(response);
                return;
            }
            const payload = root.payloadObject(response);
            if (!payload) {
                root.estimateState = "error";
                root.estimateError = "The estimate answer was empty.";
                return;
            }
            root.applyEstimate(payload);
        });
    }

    function applyEstimate(payload) {
        root.estimate = payload;
        root.estimateId = payload.id ? String(payload.id) : "";
        const state = payload.state ? String(payload.state) : "";
        if (state === "ready") {
            root.estimateState = "ready";
            root.estimateError = "";
            root.estimatePollTimer.stop();
        } else if (state === "failed" || state === "cancelled") {
            root.estimateState = "error";
            root.estimateErrorReason = payload.reason ? String(payload.reason) : "";
            root.estimateError = root.estimateErrorReason.length > 0
                ? root.errorReasonText(root.estimateErrorReason)
                : "The estimate did not finish.";
            root.estimatePollTimer.stop();
        } else {
            root.estimateState = "pending";
            root.estimateError = "";
            if (root.estimateId.length > 0) root.estimatePollTimer.restart();
        }
    }

    function pollEstimate() {
        if (root.estimateId.length === 0 || !root.api) {
            root.estimatePollTimer.stop();
            return;
        }
        root.estimateGeneration += 1;
        const generation = root.estimateGeneration;
        root.api.get("/api/downloads/estimates/" + encodeURIComponent(root.estimateId), function(response) {
            if (generation !== root.estimateGeneration) return;
            if (!response || response.ok !== true) {
                root.estimateState = "error";
                root.estimateErrorReason = response && response.errorReason ? String(response.errorReason) : "";
                root.estimateError = root.responseError(response);
                root.estimatePollTimer.stop();
                return;
            }
            const payload = root.payloadObject(response);
            if (payload) root.applyEstimate(payload);
        });
    }

    function startDownload() {
        if (root.pendingAction.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        if (!root.hasSelectedDevice) {
            root.actionError = "Choose a device before starting the download.";
            return;
        }
        const selection = root.buildSelection(false);
        if (!selection) {
            root.actionError = "The download selection is incomplete: " + root.selectionError;
            return;
        }
        const video = root.videoId.trim();
        if (video.length === 0) {
            root.actionError = "Enter a video public ID first.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingAction = "start";
        root.api.post("/api/downloads", {
            requestId: root.uuid(),
            video: video,
            deviceId: root.selectedDeviceId,
            device: root.deviceCapabilities,
            selection: selection
        }, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not start the download: " + root.responseError(response);
                return;
            }
            const created = root.payloadObject(response);
            if (created) root.updateDownload(created);
            else root.loadDownloads(true);
            root.notice = "Download started.";
        });
    }

    function canCancel(state) {
        return ["queued", "preparing", "paused", "ready", "fetched"].indexOf(String(state || "")) >= 0;
    }

    function canRetry(state) {
        return String(state || "") === "failed";
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Timer {
        id: estimatePollTimer
        interval: 1500
        repeat: true
        running: false
        onTriggered: root.pollEstimate()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            ExtrasPageHeader {
                id: header
                width: parent.width
                title: "Downloads"
                subtitle: "Prepare and manage offline downloads over the server download API."
                iconName: "download"
            }

            Rectangle {
                id: unavailableCard
                objectName: "downloadsUnavailableCard"
                width: parent.width
                height: unavailableColumn.implicitHeight + 24
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                border.width: 1
                border.color: DesktopTheme.color.border

                Column {
                    id: unavailableColumn
                    x: 14
                    y: 12
                    width: parent.width - 28
                    spacing: 5

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopIcon {
                            Layout.alignment: Qt.AlignTop
                            name: "warning"
                            size: 15
                            tone: "warning"
                        }

                        DesktopText {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            text: "Local transfer and offline playback are unavailable"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    DesktopText {
                        width: parent.width
                        text: "This client can list downloads, read a video's choices and estimates, and start, cancel or retry a download through the public API. Transferring finished files to this device, confirming a fetch, device presets and offline playback are not available on master yet; they depend on the open offline downloads plan (U12, U13, U17, U19)."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            Rectangle {
                objectName: "downloadsActionError"
                width: parent.width
                height: downloadsErrorLabel.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: downloadsErrorLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Rectangle {
                objectName: "downloadsNotice"
                width: parent.width
                height: downloadsNoticeLabel.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: downloadsNoticeLabel
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            DesktopCard {
                width: parent.width
                title: "Your downloads"

                Column {
                    width: parent.width
                    spacing: 12

                    Row {
                        width: parent.width
                        spacing: 10

                        DesktopComboBox {
                            id: deviceSelector
                            objectName: "downloadsDeviceSelector"
                            width: Math.min(300, parent.width * 0.6)
                            label: "Device"
                            options: root.deviceOptions
                            value: root.selectedDeviceId
                            placeholderText: "All devices"
                            onOptionSelected: function(value) { root.selectDevice(value); }
                        }

                        DesktopButton {
                            text: "Refresh"
                            iconName: "refresh"
                            size: "sm"
                            variant: "ghost"
                            anchors.bottom: parent.bottom
                            onClicked: {
                                root.loadDevices();
                                root.loadDownloads(false);
                            }
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.devicesState === "error"
                        text: "Could not load devices: " + root.devicesError
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.devicesState === "ready" && root.devices.length === 0
                        text: "No registered devices yet. Register a device to start downloads."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopSpinner {
                        id: loadingSpinner
                        visible: root.downloadsState === "loading"
                        running: visible
                        anchors.horizontalCenter: parent.horizontalCenter
                    }

                    DesktopErrorState {
                        id: downloadsErrorState
                        width: parent.width
                        height: Math.max(160, implicitHeight)
                        visible: root.downloadsState === "error"
                        title: "Could not load downloads"
                        message: root.downloadsError
                        onRetryRequested: root.loadDownloads(false)
                    }

                    DesktopEmptyState {
                        id: downloadsEmptyState
                        width: parent.width
                        height: Math.max(160, implicitHeight)
                        visible: root.downloadsState === "ready" && root.downloads.length === 0
                        iconName: "download"
                        title: "No downloads yet."
                        description: "Start a download below to queue it on the server."
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.downloadsState === "ready" && root.downloads.length > 0

                        Repeater {
                            id: downloadsRepeater
                            model: root.downloads

                            delegate: Rectangle {
                                readonly property var downloadData: modelData
                                readonly property string downloadId: downloadData && downloadData.id
                                    ? String(downloadData.id) : ""
                                readonly property string downloadState: downloadData && downloadData.state
                                    ? String(downloadData.state) : ""
                                width: parent.width
                                height: downloadColumn.implicitHeight + 20
                                radius: DesktopTheme.radius.lg
                                color: DesktopTheme.color.secondary
                                border.width: 1
                                border.color: DesktopTheme.color.border

                                Column {
                                    id: downloadColumn
                                    x: 12
                                    y: 10
                                    width: parent.width - 24
                                    spacing: 6

                                    RowLayout {
                                        width: parent.width
                                        spacing: 8

                                        DesktopBadge {
                                            Layout.alignment: Qt.AlignVCenter
                                            text: root.stateLabel(downloadState)
                                            variant: root.stateVariant(downloadState)
                                        }

                                        DesktopText {
                                            Layout.fillWidth: true
                                            Layout.minimumWidth: 0
                                            Layout.alignment: Qt.AlignVCenter
                                            text: downloadData
                                                ? ("Video " + String(downloadData.video || "deleted")
                                                    + " · Device " + String(downloadData.device || ""))
                                                : ""
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideMiddle
                                        }

                                        DesktopButton {
                                            Layout.alignment: Qt.AlignVCenter
                                            text: root.pendingAction === "cancel:" + downloadId ? "Cancelling…" : "Cancel"
                                            size: "sm"
                                            variant: "ghost"
                                            visible: root.canCancel(downloadState)
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.cancelDownload(downloadId)
                                        }

                                        DesktopButton {
                                            Layout.alignment: Qt.AlignVCenter
                                            text: root.pendingAction === "retry:" + downloadId ? "Retrying…" : "Retry"
                                            size: "sm"
                                            variant: "secondary"
                                            visible: root.canRetry(downloadState)
                                            enabled: root.pendingAction.length === 0
                                            onClicked: root.retryDownload(downloadId)
                                        }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: {
                                            if (!downloadData) return "";
                                            const parts = [root.formatSelection(downloadData.selection)];
                                            if (downloadData.stage) parts.push("stage " + String(downloadData.stage));
                                            if (downloadData.progressPercent !== undefined && downloadData.progressPercent !== null) {
                                                parts.push(String(downloadData.progressPercent) + "%");
                                            }
                                            if (downloadData.queuePosition !== undefined && downloadData.queuePosition !== null) {
                                                parts.push("queue " + String(downloadData.queuePosition));
                                            }
                                            return parts.filter(function(part) { return part.length > 0; }).join(" · ");
                                        }
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: downloadData && downloadData.reason !== null && downloadData.reason !== undefined
                                        text: downloadData && downloadData.reason
                                            ? "Reason: " + root.downloadReasonText(downloadData.reason)
                                                + " (" + String(downloadData.reason) + ")" : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: downloadData && (downloadState === "failed") ? DesktopTheme.color.destructive
                                            : DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: downloadData && downloadData.fileBytes !== null && downloadData.fileBytes !== undefined
                                        text: downloadData && downloadData.fileBytes !== null && downloadData.fileBytes !== undefined
                                            ? "File: " + root.formatBytes(downloadData.fileBytes) : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: downloadData && downloadData.estimate !== null && downloadData.estimate !== undefined
                                        text: downloadData && downloadData.estimate
                                            ? "Estimate: " + root.formatBytes(downloadData.estimate.estimatedBytes)
                                                + " · " + root.formatEstimateSummary(downloadData.estimate) : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: downloadData && downloadData.createdAt
                                        text: downloadData && downloadData.createdAt
                                            ? "Created " + String(downloadData.createdAt)
                                                + (downloadData.readyAt ? " · Ready " + String(downloadData.readyAt) : "")
                                                + (downloadData.purgeAfter ? " · Purge after " + String(downloadData.purgeAfter) : "")
                                            : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                            }
                        }
                    }
                }
            }

            DesktopCard {
                width: parent.width
                title: "New download"

                Column {
                    width: parent.width
                    spacing: 12

                    Row {
                        width: parent.width
                        spacing: 10

                        DesktopTextField {
                            id: videoInput
                            objectName: "downloadsVideoInput"
                            width: Math.max(0, parent.width - loadChoicesButton.width - 10)
                            placeholderText: "Video public ID"
                            text: root.videoId
                            onTextChanged: root.videoId = text
                            onAccepted: root.loadChoices()
                        }

                        DesktopButton {
                            id: loadChoicesButton
                            objectName: "downloadsLoadChoicesButton"
                            text: root.choicesState === "loading" ? "Loading…" : "Load choices"
                            size: "sm"
                            variant: "secondary"
                            enabled: root.choicesState !== "loading" && root.videoId.trim().length > 0
                            onClicked: root.loadChoices()
                        }
                    }

                    DesktopText {
                        width: parent.width
                        text: root.hasSelectedDevice
                            ? "Device for the download: " + root.selectedDeviceName
                            : "Choose a device in the Your downloads panel before starting a download."
                        typeRole: DesktopTheme.text.caption
                        color: root.hasSelectedDevice ? DesktopTheme.color.mutedForeground : DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopSpinner {
                        visible: root.choicesState === "loading"
                        running: visible
                        anchors.horizontalCenter: parent.horizontalCenter
                    }

                    DesktopErrorState {
                        id: choicesErrorState
                        width: parent.width
                        height: Math.max(150, implicitHeight)
                        visible: root.choicesState === "error"
                        title: "Could not load the video's choices"
                        message: root.choicesError
                        onRetryRequested: root.loadChoices()
                    }

                    Column {
                        width: parent.width
                        spacing: 14
                        visible: root.choicesState === "ready" && root.choices !== null

                        Rectangle {
                            width: parent.width
                            height: originalColumn.implicitHeight + 16
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.secondary
                            border.width: 1
                            border.color: root.choiceOriginal ? DesktopTheme.color.primary : DesktopTheme.color.border

                            Column {
                                id: originalColumn
                                x: 10
                                y: 8
                                width: parent.width - 20
                                spacing: 4

                                DesktopCheckBox {
                                    objectName: "downloadsOriginalCheckbox"
                                    text: "Original (the source file byte for byte)"
                                    checked: root.choiceOriginal
                                    enabled: root.choices && root.choices.original && root.choices.original.available === true
                                    onToggled: function(checked) { root.selectOriginal(checked); }
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: root.choices && root.choices.original && root.choices.original.available !== true
                                    text: root.choices && root.choices.original
                                        ? "Unavailable: " + root.reasonText(root.choices.original.reason)
                                            + " (" + String(root.choices.original.reason) + ")"
                                        : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6

                            DesktopText {
                                width: parent.width
                                text: "RESOLUTION"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Flow {
                                id: resolutionFlow
                                width: parent.width
                                spacing: 6

                                Repeater {
                                    id: resolutionRepeater
                                    model: root.resolutionChoices

                                    delegate: Column {
                                        readonly property var optionData: modelData
                                        width: Math.min(resolutionFlow.width, 280)
                                        readonly property string optionId: optionData && optionData.id ? String(optionData.id) : ""
                                        readonly property bool selected: !root.choiceOriginal && root.selectedResolution === optionId
                                        spacing: 2

                                        DesktopButton {
                                            objectName: "downloadsResolution-" + optionId
                                            text: optionData
                                                ? optionId + " (" + String(optionData.width) + "×" + String(optionData.height) + ")"
                                                : optionId
                                            size: "sm"
                                            variant: selected ? "primary" : (optionData && optionData.available ? "secondary" : "ghost")
                                            enabled: optionData && optionData.available === true
                                            onClicked: root.selectResolution(optionId)
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: optionData && optionData.available !== true
                                            text: optionData && optionData.reason
                                                ? root.reasonText(optionData.reason) + " (" + String(optionData.reason) + ")" : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                    }
                                }
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6

                            DesktopText {
                                width: parent.width
                                text: "VIDEO CODEC"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Flow {
                                id: codecFlow
                                width: parent.width
                                spacing: 6

                                Repeater {
                                    id: codecRepeater
                                    model: root.codecChoices

                                    delegate: Column {
                                        readonly property var codecData: modelData
                                        width: Math.min(codecFlow.width, 280)
                                        readonly property string codecName: codecData && codecData.codec ? String(codecData.codec) : ""
                                        readonly property bool selected: !root.choiceOriginal && root.selectedCodec === codecName
                                        spacing: 2

                                        DesktopButton {
                                            objectName: "downloadsCodec-" + codecName
                                            text: codecName.toUpperCase()
                                                + (codecData && codecData.hdr && codecData.hdr.available ? " · HDR" : "")
                                            size: "sm"
                                            variant: selected ? "primary" : (codecData && codecData.available ? "secondary" : "ghost")
                                            enabled: codecData && codecData.available === true
                                            onClicked: root.selectCodec(codecName)
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: codecData && codecData.available !== true
                                            text: codecData && codecData.reason
                                                ? root.reasonText(codecData.reason) + " (" + String(codecData.reason) + ")" : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                    }
                                }
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6
                            visible: root.selectedCodecEntry !== null

                            DesktopCheckBox {
                                objectName: "downloadsKeepHdrCheckbox"
                                text: "Keep HDR (10-bit)"
                                checked: root.keepHdr
                                enabled: root.selectedCodecEntry !== null && root.selectedCodecEntry.hdr
                                    && root.selectedCodecEntry.hdr.available === true
                                onToggled: function(checked) { root.selectKeepHdr(checked); }
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.selectedCodecEntry !== null && root.selectedCodecEntry.hdr
                                    && root.selectedCodecEntry.hdr.available !== true
                                text: root.selectedCodecEntry && root.selectedCodecEntry.hdr
                                    && root.selectedCodecEntry.hdr.reason
                                    ? "HDR keeps are unavailable: " + root.reasonText(root.selectedCodecEntry.hdr.reason)
                                        + " (" + String(root.selectedCodecEntry.hdr.reason) + ")" : ""
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6

                            DesktopText {
                                width: parent.width
                                text: "RATE MODE"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Flow {
                                id: rateFlow
                                width: parent.width
                                spacing: 6

                                Repeater {
                                    id: rateModeRepeater
                                    model: root.activeRateModes

                                    delegate: Column {
                                        readonly property var modeData: modelData
                                        width: Math.min(rateFlow.width, 280)
                                        readonly property string modeName: modeData && modeData.mode ? String(modeData.mode) : ""
                                        readonly property bool selected: !root.choiceOriginal && root.selectedRateMode === modeName
                                        spacing: 2

                                        DesktopButton {
                                            objectName: "downloadsRateMode-" + modeName
                                            text: root.formatRateMode(modeName)
                                            size: "sm"
                                            variant: selected ? "primary" : (modeData && modeData.available ? "secondary" : "ghost")
                                            enabled: modeData && modeData.available === true
                                            onClicked: root.selectRateMode(modeName)
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: modeData && modeData.available !== true
                                            text: modeData && modeData.reason
                                                ? root.reasonText(modeData.reason) + " (" + String(modeData.reason) + ")" : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                    }
                                }
                            }

                            DesktopTextField {
                                objectName: "downloadsRateValue"
                                width: Math.min(320, parent.width)
                                label: "Rate value"
                                placeholderText: root.selectedRateMode === "quality"
                                    ? "Quality level 1 to 5"
                                    : (root.selectedRateMode === "bitrate"
                                        ? "Average bitrate in bits per second"
                                        : "Target file size in bytes")
                                text: root.rateValueText
                                enabled: !root.choiceOriginal
                                onTextChanged: root.rateValueText = text
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6
                            visible: root.audioTrackChoices.length > 0

                            DesktopText {
                                width: parent.width
                                text: "AUDIO TRACKS"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                id: audioTracksRepeater
                                model: root.audioTrackChoices

                                delegate: Column {
                                    readonly property var trackData: modelData
                                    readonly property var streamIndex: trackData && trackData.streamIndex !== undefined
                                        ? Number(trackData.streamIndex) : -1
                                    readonly property bool selected: root.selectedAudioStreams.indexOf(streamIndex) >= 0
                                    width: parent ? parent.width : 0
                                    spacing: 2

                                    DesktopCheckBox {
                                        width: parent.width
                                        text: "Track " + String(streamIndex)
                                            + (trackData && trackData.codec ? " · " + String(trackData.codec).toUpperCase() : "")
                                            + (trackData && trackData.language ? " · " + String(trackData.language) : "")
                                            + (trackData && trackData.channels ? " · " + String(trackData.channels) + " ch" : "")
                                            + (trackData && trackData.action === "convert" ? " · converted to AAC" : " · copied")
                                            + (trackData && trackData.default === true ? " · default" : "")
                                        checked: selected
                                        enabled: !root.choiceOriginal
                                        onToggled: function(checked) { root.toggleAudioStream(streamIndex, checked); }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: trackData && trackData.title && String(trackData.title).length > 0
                                        text: trackData && trackData.title ? String(trackData.title) : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 4
                            visible: root.subtitleTrackChoices.length > 0

                            DesktopText {
                                width: parent.width
                                text: "SUBTITLE TRACKS"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: root.subtitleTrackChoices

                                delegate: DesktopText {
                                    readonly property var trackData: modelData
                                    width: parent.width
                                    text: trackData
                                        ? (String(trackData.language || trackData.key || "") + " · "
                                            + String(trackData.codec || "") + " · "
                                            + (trackData.delivery === "burn_in" ? "burned in" : "soft")
                                            + (trackData.default === true ? " · default" : "")
                                            + (trackData.reason ? " · " + root.reasonText(trackData.reason) : ""))
                                        : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }
                        }

                        DesktopText {
                            objectName: "downloadsSelectionError"
                            width: parent.width
                            visible: root.selectionError.length > 0
                            text: root.selectionError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Row {
                            width: parent.width
                            spacing: 10

                            DesktopButton {
                                id: estimateButton
                                objectName: "downloadsEstimateButton"
                                text: root.estimateState === "loading" ? "Estimating…" : "Estimate size"
                                size: "sm"
                                variant: "secondary"
                                enabled: root.estimateState !== "loading" && root.pendingAction.length === 0
                                onClicked: root.requestEstimate()
                            }

                            DesktopButton {
                                id: startButton
                                objectName: "downloadsStartButton"
                                text: root.pendingAction === "start" ? "Starting…" : "Start download"
                                size: "sm"
                                variant: "primary"
                                enabled: root.pendingAction.length === 0 && root.hasSelectedDevice
                                onClicked: root.startDownload()
                            }
                        }

                        Rectangle {
                            id: estimateCard
                            objectName: "downloadsEstimateCard"
                            width: parent.width
                            height: estimateColumn.implicitHeight + 20
                            visible: root.estimateState === "loading" || root.estimateState === "pending"
                                || root.estimateState === "ready" || root.estimateState === "error"
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.secondary
                            border.width: 1
                            border.color: root.estimateState === "error" ? DesktopTheme.color.destructive : DesktopTheme.color.border

                            Column {
                                id: estimateColumn
                                x: 12
                                y: 10
                                width: parent.width - 24
                                spacing: 5

                                DesktopText {
                                    width: parent.width
                                    text: {
                                        if (root.estimateState === "loading") return "Requesting estimate…";
                                        if (root.estimateState === "error") return "Estimate failed";
                                        if (root.estimateState === "pending") return "Estimate pending";
                                        if (root.estimateState === "ready") return "Estimate ready";
                                        return "";
                                    }
                                    typeRole: DesktopTheme.text.subtitle
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopSpinner {
                                    visible: root.estimateState === "pending" || root.estimateState === "loading"
                                    running: visible
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: root.estimateState === "error"
                                    text: root.estimateError
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.destructive
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: root.estimate !== null && root.estimate.estimatedBytes !== null
                                        && root.estimate.estimatedBytes !== undefined
                                        && root.estimateState !== "error"
                                    text: root.estimate && root.estimate.estimatedBytes !== null
                                        && root.estimate.estimatedBytes !== undefined
                                        ? "Estimated size: " + root.formatBytes(root.estimate.estimatedBytes)
                                            + " (" + String(root.estimate.estimatedBytes) + " bytes)" : ""
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: root.estimate !== null && root.estimate.quality
                                        && root.estimateState === "ready"
                                    text: root.estimate && root.estimate.quality
                                        ? "Quality: " + root.formatEstimateSummary(root.estimate.quality) : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: root.estimateState === "pending" && root.estimate !== null
                                        && root.estimate.state !== "ready"
                                    text: {
                                        if (!root.estimate) return "";
                                        const parts = [String(root.estimate.state || "")];
                                        if (root.estimate.queuePosition !== null && root.estimate.queuePosition !== undefined) {
                                            parts.push("queue " + String(root.estimate.queuePosition));
                                        }
                                        if (root.estimate.progressPercent !== undefined && root.estimate.progressPercent !== null) {
                                            parts.push(String(root.estimate.progressPercent) + "%");
                                        }
                                        return parts.join(" · ");
                                    }
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: 8
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }

    Component.onCompleted: root.loadAll()
}
