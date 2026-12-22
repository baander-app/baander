import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Starts the download of one video: resolution, codec, rate, audio and HDR as the server offers them
 * to this computer, with the reason of every refused choice, a size estimate that follows the
 * selection, and the device's presets. Any change by hand leaves the preset in use.
 */
Popup {
    id: root
    objectName: "downloadDialog"

    property DownloadRequests requests: null
    property string videoId: ""
    /** `title`, `titleKind` and `titleId`, kept with the download for its file name and offline progress. */
    property var title: ({})
    /** The device the download is for; empty for this computer. */
    property string otherDeviceId: ""

    /** `loading`, `ready` or `error`. */
    property string choicesState: "loading"
    property string choicesError: ""
    property var choices: null

    property bool original: false
    property string resolution: ""
    property string videoCodec: ""
    property string rateMode: "quality"
    property int qualityLevel: 3
    property string bitrateText: "8"
    property string sizeText: "2"
    property bool keepHdr: false
    property var audioStreams: []
    property string subtitleKey: ""
    property bool burnIn: false
    property string presetId: ""

    /** `idle`, `loading`, `ready` or `error`; while loading, `estimate` holds the queue position or progress. */
    property string estimateState: "idle"
    property string estimateError: ""
    property var estimate: null

    property bool starting: false
    property string errorText: ""
    /** Counts the requests whose earlier answers no longer matter. */
    property int choicesSerial: 0
    property int estimateSerial: 0

    readonly property var codecEntry: root.choices
        ? root.choices.codecs.find(entry => entry.codec === root.videoCodec) || null : null
    readonly property var rateModeChoices: root.codecEntry
        ? (root.keepHdr ? root.codecEntry.hdr.rateModes : root.codecEntry.rateModes) : []
    /** The chosen rate mode, or the first one the codec and HDR choice allow. */
    readonly property string effectiveRateMode: {
        const allowed = root.rateModeChoices.filter(entry => entry.available);
        if (allowed.length === 0 || allowed.some(entry => entry.mode === root.rateMode)) return root.rateMode;
        return allowed[0].mode;
    }
    readonly property var subtitle: root.choices
        ? root.choices.subtitleTracks.find(track => track.key === root.subtitleKey) || null : null
    /** Why the selection cannot be sent yet. */
    readonly property string selectionProblem: root.findProblem()
    readonly property var selection: root.buildSelection()
    readonly property string selectionKey: root.selection ? JSON.stringify(root.selection) : ""
    readonly property var presetChoices: root.buildPresetChoices()
    readonly property string targetDeviceId: root.otherDeviceId || (root.requests ? root.requests.deviceId : "")
    readonly property var deviceOptions: {
        const others = root.requests ? root.requests.devices.filter(device => device.publicId !== root.requests.deviceId) : [];
        return [{ label: "This computer", value: "" }].concat(others.map(
            device => ({ label: String(device.name || device.publicId), value: String(device.publicId) })));
    }
    readonly property double freeBytes: root.requests && root.requests.downloads ? root.requests.downloads.freeBytes : -1
    readonly property double estimatedBytes: root.estimateState === "ready" && root.estimate
        && root.estimate.estimatedBytes !== null ? Number(root.estimate.estimatedBytes) : -1
    readonly property bool canStart: root.choicesState === "ready" && !root.starting
        && (root.presetId.length > 0 || root.selection !== null)

    readonly property alias presets: presetPicker
    readonly property alias resolutionBox: resolutionBox
    readonly property alias audioRepeater: audioRepeater
    readonly property alias startButton: startButton

    /** The server created the download `row`. */
    signal started(var row)

    parent: Overlay.overlay
    modal: true
    focus: true
    padding: 0
    closePolicy: Popup.CloseOnEscape
    width: parent ? Math.min(560, parent.width - 32) : 560
    height: parent ? Math.min(parent.height - 32, header.height + footer.height + form.implicitHeight) : 640
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.round((parent.height - height) / 2) : 0
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    onClosed: {
        root.choicesSerial += 1;
        root.dropEstimate();
    }
    onSelectionKeyChanged: root.requestEstimate(400)

    /**
     * Opens for `target`, which holds `videoId`, `title`, `titleKind` and `titleId`. `reason` is the
     * server's code when it refused to start the download from a preset.
     */
    function openFor(target, reason) {
        root.videoId = String(target.videoId);
        root.title = { title: target.title || "", titleKind: target.titleKind || "", titleId: target.titleId || "" };
        root.otherDeviceId = "";
        root.choices = null;
        root.starting = false;
        root.errorText = reason ? DownloadText.reason(reason) + "." : "";
        root.open();
        presetPicker.load();
        root.loadChoices();
    }

    /** Reads the choices; the first answer selects defaults, a later one keeps the selection. */
    function loadChoices() {
        const serial = ++root.choicesSerial;
        if (!root.choices) root.choicesState = "loading";
        const body = { video: root.videoId, device: root.requests.downloads.deviceCapabilities() };
        root.requests.http.post("/api/downloads/choices", body, function(response) {
            if (serial !== root.choicesSerial) return;
            if (!root.requests.http.ok(response)) {
                if (root.choices) return;
                root.choicesError = DownloadText.failure(response, "Could not load the download choices.");
                root.choicesState = "error";
                return;
            }
            const first = root.choices === null;
            root.choices = root.requests.http.payload(response);
            root.choicesState = "ready";
            if (first) root.selectDefaults();
        });
    }

    function selectDefaults() {
        const offered = root.choices.resolutions.filter(entry => entry.available);
        const resolution = offered.find(entry => entry.id === "1080p") || offered.find(entry => entry.id === "source")
            || offered[offered.length - 1] || root.choices.resolutions[0];
        const codec = root.choices.codecs.find(entry => entry.available) || root.choices.codecs[0];
        root.original = false;
        root.resolution = resolution ? String(resolution.id) : "";
        root.videoCodec = codec ? String(codec.codec) : "";
        root.rateMode = "quality";
        root.qualityLevel = 3;
        root.bitrateText = "8";
        root.sizeText = "2";
        root.keepHdr = false;
        root.audioStreams = root.streamsFor([]);
        root.subtitleKey = "";
        root.burnIn = false;
        root.presetId = "";
    }

    /** One track per language, its default one first; without a match the title's default track. */
    function streamsFor(languages) {
        const tracks = root.choices.audioTracks;
        const chosen = languages.map(language => tracks.find(track => track.default && track.language === language)
                || tracks.find(track => track.language === language))
            .filter(track => !!track).map(track => track.streamIndex);
        if (chosen.length > 0) return chosen;
        const fallback = tracks.find(track => track.default) || tracks[0];
        return fallback ? [fallback.streamIndex] : [];
    }

    /** The resolution at or below a preset's that the source and the member's limit allow. */
    function atCeiling(wanted) {
        const tiers = root.choices.resolutions.filter(entry => entry.id !== "source");
        const source = root.choices.resolutions.find(entry => entry.id === "source");
        const ceiling = tiers.findIndex(entry => entry.id === wanted);
        const lower = tiers.slice(0, ceiling < 0 ? tiers.length : ceiling + 1).reverse();
        const wholeFrame = ceiling < 0 || tiers[ceiling].reason === "above_source";
        const fitting = (wholeFrame && source ? [source] : []).concat(lower)
            .find(entry => entry.reason !== "above_source" && entry.reason !== "user_cap");
        return String(fitting ? fitting.id : wanted);
    }

    /** Shows what the server makes of a preset for this video; its HDR applies to HDR sources only. */
    function applyPreset(preset) {
        const wanted = preset.choices;
        const codec = root.choices.codecs.find(entry => entry.codec === wanted.videoCodec);
        const subtitle = wanted.subtitleLanguage
            ? root.choices.subtitleTracks.find(track => track.language === wanted.subtitleLanguage) : null;
        root.original = false;
        root.resolution = root.atCeiling(wanted.resolution);
        root.videoCodec = wanted.videoCodec;
        root.rateMode = wanted.rateMode;
        if (wanted.rateMode === "quality") root.qualityLevel = wanted.rateValue;
        else if (wanted.rateMode === "bitrate") root.bitrateText = String(wanted.rateValue / 1e6);
        else root.sizeText = String(wanted.rateValue / Math.pow(1024, 3));
        root.keepHdr = wanted.keepHdr === true && !!codec && codec.hdr.available;
        root.audioStreams = root.streamsFor(wanted.audioLanguages);
        root.subtitleKey = subtitle ? String(subtitle.key) : "";
        root.burnIn = wanted.burnInSubtitles === true;
        root.presetId = String(preset.id);
        root.errorText = "";
    }

    function decimal(text) {
        // A decimal comma is what several keyboards type.
        return Number(String(text).trim().replace(",", "."));
    }

    function rateValue() {
        if (root.effectiveRateMode === "quality") return root.qualityLevel;
        if (root.effectiveRateMode === "bitrate") return Math.round(root.decimal(root.bitrateText) * 1e6);
        return Math.round(root.decimal(root.sizeText) * Math.pow(1024, 3));
    }

    /** `hint`, or the server's reason when it offers none of `entries`. */
    function unavailable(entries, hint) {
        const refused = entries.length > 0 && !entries.some(entry => entry.available);
        return refused ? DownloadText.reason(entries[0].reason) + "." : hint;
    }

    function findProblem() {
        if (!root.choices || root.original) return "";
        const resolution = root.choices.resolutions.find(entry => entry.id === root.resolution);
        if (!resolution || !resolution.available) return root.unavailable(root.choices.resolutions, "Choose another resolution.");
        const codec = root.codecEntry && (root.keepHdr ? root.codecEntry.hdr : root.codecEntry);
        if (!codec || !codec.available) return root.unavailable(root.choices.codecs, "Choose another video codec.");
        if (!root.rateModeChoices.some(entry => entry.available)) return root.unavailable(root.rateModeChoices, "");
        if (!(root.rateValue() >= 1)) return "Enter a number above 0.";
        if (root.choices.audioTracks.length > 0 && root.audioStreams.length === 0) return "Choose at least one audio track.";
        return "";
    }

    function buildSelection() {
        if (!root.choices || root.selectionProblem.length > 0) return null;
        if (root.original) return root.choices.original.available ? { original: true } : null;
        return {
            original: false,
            resolution: root.resolution,
            videoCodec: root.videoCodec,
            rateMode: root.effectiveRateMode,
            rateValue: root.rateValue(),
            audioStreams: root.audioStreams.slice().sort((left, right) => left - right),
            keepHdr: root.keepHdr
        };
    }

    function buildPresetChoices() {
        if (!root.selection || root.selection.original) return null;
        const languages = [];
        for (const stream of root.selection.audioStreams) {
            const track = root.choices.audioTracks.find(entry => entry.streamIndex === stream);
            if (track && track.language && languages.indexOf(track.language) < 0) languages.push(track.language);
        }
        return {
            resolution: root.selection.resolution,
            videoCodec: root.selection.videoCodec,
            rateMode: root.selection.rateMode,
            rateValue: root.selection.rateValue,
            audioLanguages: languages,
            subtitleLanguage: root.subtitle ? root.subtitle.language : null,
            burnInSubtitles: root.burnIn,
            keepHdr: root.selection.keepHdr
        };
    }

    function dropEstimate() {
        root.estimateSerial += 1;
        estimateTimer.stop();
        root.estimateState = "idle";
        root.estimate = null;
    }

    /** Waits `delay` first, so a number being typed asks once. */
    function requestEstimate(delay) {
        root.dropEstimate();
        if (!root.visible || root.selection === null) return;
        root.estimateState = "loading";
        estimateTimer.schedule(delay, function() {
            const body = {
                video: root.videoId, device: root.requests.downloads.deviceCapabilities(), selection: root.selection
            };
            root.requests.http.post("/api/downloads/estimates", body, root.estimateAnswer(root.estimateSerial));
        });
    }

    function estimateAnswer(serial) {
        return function(response) {
            if (serial !== root.estimateSerial) return;
            const answer = root.requests.http.payload(response);
            if (answer && answer.state === "ready") {
                root.estimate = answer;
                root.estimateState = "ready";
            } else if (answer && (answer.state === "queued" || answer.state === "running")) {
                root.estimate = answer;
                estimateTimer.schedule(1000, function() {
                    root.requests.http.get("/api/downloads/estimates/" + encodeURIComponent(answer.id), {}, root.estimateAnswer(serial));
                });
            } else {
                root.estimateError = answer && answer.reason ? DownloadText.reason(answer.reason) + "."
                    : DownloadText.failure(response, "The size could not be estimated.");
                root.estimateState = "error";
            }
        };
    }

    function estimateText() {
        if (root.estimateState === "error") return root.estimateError;
        if (root.estimateState === "ready") {
            return "Estimated size: " + DownloadText.bytes(root.estimate.estimatedBytes);
        }
        if (!root.estimate) return "Estimating the size…";
        return root.estimate.state === "queued"
            ? "Waiting for a slot… Position " + (root.estimate.queuePosition || 1)
            : "Measuring sample encodes… " + (root.estimate.progressPercent || 0) + "%";
    }

    function start() {
        if (!root.canStart) return;
        root.starting = true;
        root.errorText = "";
        const opened = root.choicesSerial;
        const title = root.title;
        const request = Object.assign({ video: root.videoId, deviceId: root.otherDeviceId },
                                      root.presetId.length > 0 ? { presetId: root.presetId } : { selection: root.selection });
        root.requests.withDevice(function(deviceId) {
            if (deviceId.length === 0) {
                root.refuse(opened, null, "Could not register this computer for downloads. Try again.");
                return;
            }
            if (request.deviceId.length === 0) request.deviceId = deviceId;
            root.requests.create(request, title, function(response) {
                if (!root.requests.http.ok(response)) {
                    root.refuse(opened, response, "Could not start the download. Try again.");
                    return;
                }
                root.started(root.requests.http.payload(response));
                if (opened === root.choicesSerial) root.close();
            });
        });
    }

    /** Shows a failed start in the dialog, or in a toast when the dialog has closed or shows another title. */
    function refuse(opened, response, fallback) {
        if (opened !== root.choicesSerial) {
            root.requests.report(response || {}, fallback);
            return;
        }
        root.starting = false;
        root.errorText = DownloadText.failure(response, fallback);
        // The server's choices may have changed since they were read.
        if (response && response.errorReason) root.loadChoices();
    }

    Timer {
        id: estimateTimer
        property var task: null

        function schedule(delay, task) {
            estimateTimer.task = task;
            estimateTimer.interval = delay;
            estimateTimer.restart();
        }

        onTriggered: estimateTimer.task()
    }

    /** One button per option, `{ value, label, reason }`, and one line per reason for the refused ones. */
    component ChoiceButtons: Column {
        id: group
        property string label: ""
        property var options: []
        property string value: ""
        property string objectPrefix: ""
        signal chosen(string value)

        width: parent ? parent.width : 0
        spacing: 6

        DesktopText {
            width: parent.width
            text: group.label
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        Flow {
            width: parent.width
            spacing: 6

            Repeater {
                model: group.options
                delegate: DesktopButton {
                    objectName: group.objectPrefix + modelData.value
                    text: modelData.label
                    size: "sm"
                    variant: group.value === modelData.value && enabled ? "primary" : "outline"
                    enabled: !modelData.reason
                    onClicked: group.chosen(modelData.value)
                }
            }
        }

        RefusedChoices { options: group.options }
    }

    component RefusedChoices: Column {
        id: refused
        property var options: []
        readonly property var lines: {
            const byReason = {};
            for (const option of refused.options) {
                if (option.reason) byReason[option.reason] = (byReason[option.reason] || []).concat([option.label]);
            }
            return Object.keys(byReason).map(reason => byReason[reason].join(", ") + ": " + DownloadText.reason(reason));
        }
        width: parent ? parent.width : 0
        visible: refused.lines.length > 0
        spacing: 2

        Repeater {
            model: refused.lines
            delegate: DesktopText {
                objectName: "downloadRefusal"
                width: refused.width
                text: modelData
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }
    }

    /** The kit's control drops a binding on `checked` when the person toggles it, so `chosen` follows the dialog. */
    component Choice: DesktopCheckBox {
        id: choice
        property bool chosen: false
        onChosenChanged: choice.checked = choice.chosen
    }

    /** The same for the selected value of a list. */
    component ChoiceList: DesktopComboBox {
        id: choiceList
        property string chosen: ""
        onChosenChanged: choiceList.value = choiceList.chosen
    }

    component Note: DesktopText {
        width: parent ? parent.width : 0
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    component Divider: Rectangle {
        width: parent ? parent.width : 0
        height: 1
        color: DesktopTheme.color.border
    }

    /** `entries` of the choices for ChoiceButtons and RefusedChoices. */
    function describe(entries, label) {
        return entries.map(entry => ({
            value: String(entry.id || entry.codec || entry.mode),
            label: label(entry),
            reason: entry.available ? "" : String(entry.reason || "server_cannot_encode")
        }));
    }

    contentItem: FocusScope {
        focus: true

        Column {
            id: header
            width: parent.width
            topPadding: 20
            leftPadding: 20
            rightPadding: 20
            bottomPadding: 12
            spacing: 4

            DesktopText {
                objectName: "downloadDialogTitle"
                width: parent.width - 40
                text: "Download " + (root.title.title || "video " + root.videoId)
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                fit: "wrap"
                maxLines: 2
            }

            DesktopText {
                width: parent.width - 40
                text: "Choose what the server prepares and this computer saves."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }

        DesktopScrollArea {
            id: scroll
            readonly property int inset: 12
            anchors.top: header.bottom
            anchors.bottom: footer.top
            anchors.left: parent.left
            anchors.right: parent.right

            Column {
                id: form
                x: 20
                width: scroll.availableWidth - 40
                topPadding: scroll.inset
                bottomPadding: scroll.inset
                spacing: 16

                Row {
                    visible: root.choicesState === "loading"
                    spacing: 8

                    DesktopSpinner {
                        width: 16
                        height: 16
                        running: visible
                    }

                    DesktopText {
                        text: "Loading download choices…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                DesktopErrorState {
                    objectName: "downloadChoicesError"
                    width: parent.width
                    height: Math.max(150, implicitHeight)
                    visible: root.choicesState === "error"
                    title: "No download choices"
                    message: root.choicesError
                    onRetryRequested: root.loadChoices()
                }

                Column {
                    width: parent.width
                    visible: root.choicesState === "ready"
                    spacing: 16

                    ChoiceList {
                        objectName: "downloadDeviceBox"
                        width: parent.width
                        visible: root.deviceOptions.length > 1
                        label: "Download for"
                        options: root.deviceOptions
                        chosen: root.otherDeviceId
                        onOptionSelected: function(value) {
                            root.otherDeviceId = value;
                            root.presetId = "";
                            presetPicker.load();
                        }
                    }

                    Note {
                        objectName: "downloadOtherDeviceNote"
                        visible: root.otherDeviceId.length > 0
                        text: "The choices are the ones this computer can play. The other device fetches the file itself."
                    }

                    Column {
                        width: parent.width
                        spacing: 4

                        Choice {
                            objectName: "downloadOriginal"
                            width: parent.width
                            text: "Original file"
                            chosen: root.original
                            enabled: root.choices !== null && root.choices.original.available
                            onToggled: function(checked) {
                                root.original = checked;
                                root.presetId = "";
                            }
                        }

                        Note {
                            objectName: "downloadOriginalNote"
                            text: root.choices === null ? "" : root.choices.original.available
                                ? "The source file untouched, with all of its tracks."
                                : DownloadText.reason(root.choices.original.reason)
                        }
                    }

                    Column {
                        width: parent.width
                        visible: !root.original
                        spacing: 16

                        Divider {}

                        Column {
                            width: parent.width
                            spacing: 6

                            ChoiceList {
                                id: resolutionBox
                                objectName: "downloadResolution"
                                width: parent.width
                                label: "Resolution"
                                options: root.choices === null ? [] : root.choices.resolutions.map(entry => ({
                                    label: DownloadText.resolution(entry), value: String(entry.id), disabled: !entry.available
                                }))
                                chosen: root.resolution
                                onOptionSelected: function(value) {
                                    root.resolution = value;
                                    root.presetId = "";
                                }
                            }

                            RefusedChoices {
                                options: root.choices === null ? []
                                    : root.describe(root.choices.resolutions, entry => entry.id === "source" ? "Source" : entry.id)
                            }
                        }

                        ChoiceButtons {
                            label: "Video codec"
                            objectPrefix: "downloadCodec-"
                            options: root.choices === null ? []
                                : root.describe(root.choices.codecs, entry => DownloadText.codec(entry.codec))
                            value: root.videoCodec
                            onChosen: function(value) {
                                root.videoCodec = value;
                                root.keepHdr = false;
                                root.presetId = "";
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 4

                            Choice {
                                objectName: "downloadKeepHdr"
                                width: parent.width
                                text: "Keep HDR"
                                chosen: root.keepHdr
                                enabled: root.codecEntry !== null && root.codecEntry.hdr.available
                                onToggled: function(checked) {
                                    root.keepHdr = checked;
                                    root.presetId = "";
                                }
                            }

                            Note {
                                objectName: "downloadHdrNote"
                                visible: root.codecEntry !== null && !root.codecEntry.hdr.available
                                text: visible ? (root.codecEntry.hdr.reason === "above_source"
                                    ? "The source has no HDR" : DownloadText.reason(root.codecEntry.hdr.reason)) : ""
                            }
                        }

                        ChoiceButtons {
                            label: "Rate"
                            objectPrefix: "downloadRateMode-"
                            options: root.describe(root.rateModeChoices, entry => DownloadText.rateModeLabels[entry.mode] || entry.mode)
                            value: root.effectiveRateMode
                            onChosen: function(value) {
                                root.rateMode = value;
                                root.presetId = "";
                            }
                        }

                        ChoiceList {
                            objectName: "downloadQuality"
                            width: Math.min(240, parent.width)
                            visible: root.effectiveRateMode === "quality"
                            label: "Quality level"
                            options: DownloadText.qualityLevels
                            chosen: String(root.qualityLevel)
                            onOptionSelected: function(value) {
                                root.qualityLevel = Number(value);
                                root.presetId = "";
                            }
                        }

                        DesktopTextField {
                            objectName: "downloadBitrate"
                            width: Math.min(240, parent.width)
                            visible: root.effectiveRateMode === "bitrate"
                            label: "Average bitrate in Mbps"
                            inputMethodHints: Qt.ImhFormattedNumbersOnly
                            text: root.bitrateText
                            onTextChanged: if (text !== root.bitrateText) {
                                root.bitrateText = text;
                                root.presetId = "";
                            }
                        }

                        DesktopTextField {
                            objectName: "downloadSize"
                            width: Math.min(240, parent.width)
                            visible: root.effectiveRateMode === "size"
                            label: "Target size in GB"
                            inputMethodHints: Qt.ImhFormattedNumbersOnly
                            text: root.sizeText
                            onTextChanged: if (text !== root.sizeText) {
                                root.sizeText = text;
                                root.presetId = "";
                            }
                        }

                        Divider {}

                        Column {
                            width: parent.width
                            spacing: 8

                            DesktopText {
                                width: parent.width
                                text: "Audio"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                id: audioRepeater
                                model: root.choices === null ? [] : root.choices.audioTracks
                                delegate: Choice {
                                    objectName: "downloadAudio-" + modelData.streamIndex
                                    width: parent.width
                                    text: DownloadText.audioTrack(modelData)
                                    chosen: root.audioStreams.indexOf(modelData.streamIndex) >= 0
                                    onToggled: function(checked) {
                                        const others = root.audioStreams.filter(stream => stream !== modelData.streamIndex);
                                        root.audioStreams = checked ? others.concat([modelData.streamIndex]) : others;
                                        root.presetId = "";
                                    }
                                }
                            }

                            Note {
                                visible: root.choices !== null && root.choices.audioTracks.length === 0
                                text: "The video has no audio track."
                            }
                        }

                        Column {
                            width: parent.width
                            visible: root.choices !== null && root.choices.subtitleTracks.length > 0
                            spacing: 6

                            ChoiceList {
                                objectName: "downloadSubtitle"
                                width: parent.width
                                label: "Subtitles"
                                options: [{ label: "None", value: "" }].concat(root.choices === null ? []
                                    : root.choices.subtitleTracks.map(
                                        track => ({ label: DownloadText.subtitleTrack(track), value: String(track.key) })))
                                chosen: root.subtitleKey
                                onOptionSelected: function(value) {
                                    root.subtitleKey = value;
                                    root.burnIn = root.subtitle !== null && (root.burnIn || root.subtitle.delivery === "burn_in");
                                    root.presetId = "";
                                }
                            }

                            Choice {
                                objectName: "downloadBurnIn"
                                width: parent.width
                                text: "Burn in subtitles"
                                chosen: root.burnIn
                                enabled: root.subtitle !== null
                                onToggled: function(checked) {
                                    root.burnIn = checked;
                                    root.presetId = "";
                                }
                            }

                            Note {
                                objectName: "downloadSubtitleNote"
                                text: "Saved with a preset only. The server does not add subtitles to a converted file yet; the original file keeps its own."
                            }
                        }
                    }

                    Divider {}

                    Column {
                        width: parent.width
                        spacing: 4

                        DesktopText {
                            objectName: "downloadEstimate"
                            width: parent.width
                            visible: root.estimateState !== "idle"
                            text: visible ? root.estimateText() : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: root.estimateState === "error" ? DesktopTheme.color.destructive : DesktopTheme.color.popoverForeground
                            fit: "wrap"
                        }

                        Note {
                            objectName: "downloadEstimateQuality"
                            visible: root.estimateState === "ready" && !!root.estimate.quality
                            text: visible ? "Quality score " + Number(root.estimate.quality.meanScore).toFixed(1)
                                + ", 5th percentile " + Number(root.estimate.quality.lowScore).toFixed(1)
                                + " · " + root.estimate.quality.samples + " samples · " + root.estimate.quality.model
                                + (root.estimate.quality.basis === "sdr_approximation" ? " · an SDR approximation of the HDR picture" : "") : ""
                        }

                        DesktopText {
                            objectName: "downloadSpaceWarning"
                            width: parent.width
                            visible: root.otherDeviceId.length === 0 && root.freeBytes >= 0 && root.estimatedBytes > root.freeBytes
                            text: "This is larger than the free space in the downloads folder (" + DownloadText.bytes(root.freeBytes) + ")."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.warning
                            fit: "wrap"
                        }

                        DesktopButton {
                            objectName: "downloadEstimateRetry"
                            visible: root.estimateState === "error"
                            text: "Estimate again"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.requestEstimate(0)
                        }
                    }

                    Divider {}

                    PresetPicker {
                        id: presetPicker
                        width: parent.width
                        requests: root.requests
                        otherDeviceId: root.otherDeviceId
                        choices: root.presetChoices
                        activeId: root.presetId
                        onApplied: function(preset) { root.applyPreset(preset); }
                        onSaved: function(preset) { root.presetId = String(preset.id); }
                        onRemoved: function(id) { if (root.presetId === id) root.presetId = ""; }
                    }
                }
            }
        }

        Column {
            id: footer
            anchors.bottom: parent.bottom
            width: parent.width
            topPadding: 12
            bottomPadding: 20
            leftPadding: 20
            rightPadding: 20
            spacing: 12

            DesktopText {
                objectName: "downloadError"
                width: parent.width - 40
                visible: text.length > 0
                text: root.errorText || (root.presetId.length === 0 ? root.selectionProblem : "")
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                fit: "wrap"
            }

            Row {
                x: parent.width - width - 20
                spacing: 8

                DesktopButton {
                    objectName: "downloadCancel"
                    text: "Cancel"
                    variant: "ghost"
                    onClicked: root.close()
                }

                DesktopButton {
                    id: startButton
                    objectName: "downloadStart"
                    text: root.starting ? "Starting…" : "Start download"
                    variant: "primary"
                    enabled: root.canStart
                    onClicked: root.start()
                }
            }
        }
    }
}
