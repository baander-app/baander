import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Starts the download of one video: resolution, codec, rate, audio, subtitles and HDR as the server
 * offers them to this computer, with the reason of every refused choice, a size estimate that follows
 * the selection, and the device's presets. What the choices mean is the client core's `downloads.form`.
 */
DesktopPopup {
    id: root
    accessibleName: "Download " + (root.title.title || "video " + root.videoId)
    objectName: "downloadDialog"

    property var client: null
    property string videoId: ""
    /** `title`, `titleKind` and `titleId`, kept with the download for its file name and offline progress. */
    property var title: ({})
    /** The device the download is for; empty for this computer. */
    property string otherDeviceId: ""

    /** `loading`, `ready` or `error`. */
    property string choicesState: "loading"
    property string choicesError: ""
    property var choices: null

    readonly property var noForm: ({
        form: { original: false, resolution: "", videoCodec: "", qualityLevel: 3, bitrateText: "", sizeText: "", keepHdr: false,
                audioStreams: [], subtitles: [], burnInSubtitle: "", presetId: "" },
        rateMode: "quality", originalAvailable: false, originalNote: "", hdrAvailable: false, hdrNote: "", qualityLevels: [],
        resolutionsNotes: [], codecsNotes: [], rateModesNotes: [], subtitleTracksNotes: [], problem: "", selection: null, presetChoices: null
    })
    /** The form as the core describes it. */
    property var described: root.noForm
    /** Its options. Each is set anew only when it changes, so that a control keeps its focus. */
    property var resolutions: []
    property var codecs: []
    property var rateModes: []
    property var audioTracks: []
    property var subtitleTracks: []
    property var burnInTracks: []

    readonly property var form: root.described.form
    readonly property string resolution: root.form.resolution
    readonly property string videoCodec: root.form.videoCodec
    readonly property var audioStreams: root.form.audioStreams
    readonly property var subtitles: root.form.subtitles
    readonly property string presetId: root.form.presetId

    /** `idle`, `loading`, `ready` or `error`. */
    readonly property string estimateState: !estimate.active ? "idle" : estimate.loading ? "loading"
        : estimate.errorMessage.length > 0 ? "error" : "ready"
    /** How far the estimate of this selection is, or its result. */
    readonly property var estimated: root.estimateState === "idle" || !estimate.state || estimate.state.loading !== estimate.loading
        ? null : estimate.state.value

    property bool starting: false
    property string errorText: ""
    /** Counts the requests whose earlier answers no longer matter. */
    property int choicesSerial: 0

    readonly property var deviceOptions: [{ label: "This computer", value: "" }].concat(
        presetPicker.devices.filter(device => !device.isThis).map(device => ({ label: device.name, value: device.publicId })))
    readonly property bool canStart: root.choicesState === "ready" && !root.starting && root.described.selection !== null

    readonly property alias presets: presetPicker
    readonly property alias resolutionBox: resolutionBox
    readonly property alias audioRepeater: audioRepeater
    readonly property alias subtitleRepeater: subtitleRepeater
    readonly property alias startButton: startButton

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

    onClosed: root.choicesSerial += 1
    onChoicesStateChanged: Qt.callLater(root.enterChoices)

    /** Cancel is the only control while the choices are read, so it has got the focus. */
    function enterChoices() {
        if (root.choicesState !== "loading" && cancelButton.activeFocus) root.focusFirst();
    }

    /**
     * Opens for `target`, which holds `videoId`, `title`, `titleKind` and `titleId`. `problem` says why the
     * server refused to start the download from a preset.
     */
    function openFor(target, problem) {
        root.videoId = String(target.videoId);
        root.title = { title: target.title || "", titleKind: target.titleKind || "", titleId: target.titleId || "" };
        root.otherDeviceId = "";
        root.choices = null;
        root.described = root.noForm;
        root.starting = false;
        root.errorText = problem;
        root.open();
        root.loadChoices();
    }

    /** Reads the choices; the first answer selects defaults, a later one keeps the selection. */
    function loadChoices() {
        const serial = ++root.choicesSerial;
        if (!root.choices) root.choicesState = "loading";
        actions.call("downloads.choices", { video: root.videoId }, function(answer) {
            if (serial !== root.choicesSerial) return;
            if (!answer.ok) {
                if (root.choices) return;
                root.choicesError = answer.error;
                root.choicesState = "error";
                return;
            }
            const kept = root.choices ? { form: root.form } : {};
            root.choices = answer.value;
            // The controls get their choices before they appear.
            root.describe(kept, () => {
                if (serial === root.choicesSerial) root.choicesState = "ready";
            });
        });
    }

    /** `parameters` of `downloads.form` beside the choices. `done` is called after the answer. */
    function describe(parameters, done) {
        actions.call("downloads.form", Object.assign({ choices: root.choices }, parameters), function(answer) {
            if (answer.ok) {
                root.described = answer.value;
                for (const name of ["resolutions", "codecs", "rateModes", "audioTracks", "subtitleTracks", "burnInTracks"]) {
                    if (JSON.stringify(root[name]) !== JSON.stringify(answer.value[name])) root[name] = answer.value[name];
                }
            }
            if (done) done();
        });
    }

    /** Takes other values for members of the form. A preset is no longer in use then, unless `values` names one. */
    function change(values) { root.describe({ form: root.form, change: values }); }

    /** Sends what the dialog shows, also of a preset: the server might make something else of it by now. */
    function start() {
        if (!root.canStart) return;
        root.starting = true;
        root.errorText = "";
        const opened = root.choicesSerial;
        const request = Object.assign({ video: root.videoId, deviceId: root.otherDeviceId, selection: root.described.selection }, root.title);
        actions.call("downloads.create", request, function(answer) {
            if (!answer.ok) {
                root.refuse(opened, answer);
                return;
            }
            root.created(answer.value);
            if (opened === root.choicesSerial) root.close();
        });
    }

    /** Says that a file is being prepared, or why it could not be fetched. */
    function created(download) {
        if (download.message.length > 0) DesktopToasts.show(download.message, download.problem ? "error" : "success");
    }

    /** Shows a failed start in the dialog, or in a toast when the dialog has closed or shows another title. */
    function refuse(opened, answer) {
        if (opened !== root.choicesSerial) {
            DesktopToasts.refused(answer);
            return;
        }
        root.starting = false;
        root.errorText = answer.error;
        // The server's choices may have changed since they were read.
        if (answer.reason.length > 0) root.loadChoices();
    }

    ClientActions {
        id: actions
        client: root.client
    }

    /** One button per option, `{ value, label, available }`, and one line per reason for the refused ones. */
    component ChoiceButtons: Column {
        id: group
        property string label: ""
        property var options: []
        property var notes: []
        property string value: ""
        property string objectPrefix: ""
        signal chosen(string value)

        width: parent ? parent.width : 0
        spacing: 6

        DesktopText {
            width: parent.width
            text: group.label
            Accessible.ignored: true
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        Flow {
            width: parent.width
            spacing: 6
            Accessible.role: Accessible.Grouping
            Accessible.name: group.label

            ArrowGroup {}

            Repeater {
                model: group.options
                delegate: DesktopButton {
                    objectName: group.objectPrefix + modelData.value
                    text: modelData.label
                    size: "sm"
                    twoState: true
                    checked: group.value === modelData.value && enabled
                    variant: checked ? "primary" : "outline"
                    enabled: modelData.available
                    onClicked: group.chosen(modelData.value)
                }
            }
        }

        RefusedChoices { lines: group.notes }
    }

    component RefusedChoices: Column {
        id: refused
        property var lines: []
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

    contentItem: Item {
        ClientRead {
            id: estimate
            client: root.client
            name: "downloads.estimate"
            parameters: ({ video: root.videoId, selection: root.described.selection })
            active: root.visible && root.described.selection !== null
        }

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
                heading: true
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
                            root.change({});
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
                            chosen: root.form.original
                            enabled: root.described.originalAvailable
                            onToggled: function(checked) { root.change({ original: checked }); }
                        }

                        Note {
                            objectName: "downloadOriginalNote"
                            text: root.described.originalNote
                        }
                    }

                    Column {
                        width: parent.width
                        visible: !root.form.original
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
                                options: root.resolutions.map(
                                    entry => ({ label: entry.label, value: entry.value, disabled: !entry.available }))
                                chosen: root.resolution
                                onOptionSelected: function(value) { root.change({ resolution: value }); }
                            }

                            RefusedChoices { lines: root.described.resolutionsNotes }
                        }

                        ChoiceButtons {
                            label: "Video codec"
                            objectPrefix: "downloadCodec-"
                            options: root.codecs
                            notes: root.described.codecsNotes
                            value: root.videoCodec
                            onChosen: function(value) { root.change({ videoCodec: value }); }
                        }

                        Column {
                            width: parent.width
                            spacing: 4

                            Choice {
                                objectName: "downloadKeepHdr"
                                width: parent.width
                                text: "Keep HDR"
                                chosen: root.form.keepHdr
                                enabled: root.described.hdrAvailable
                                onToggled: function(checked) { root.change({ keepHdr: checked }); }
                            }

                            Note {
                                objectName: "downloadHdrNote"
                                visible: text.length > 0
                                text: root.described.hdrNote
                            }
                        }

                        ChoiceButtons {
                            label: "Rate"
                            objectPrefix: "downloadRateMode-"
                            options: root.rateModes
                            notes: root.described.rateModesNotes
                            value: root.described.rateMode
                            onChosen: function(value) { root.change({ rateMode: value }); }
                        }

                        ChoiceList {
                            objectName: "downloadQuality"
                            width: Math.min(240, parent.width)
                            visible: root.described.rateMode === "quality"
                            label: "Quality level"
                            options: root.described.qualityLevels
                            chosen: String(root.form.qualityLevel)
                            onOptionSelected: function(value) { root.change({ qualityLevel: Number(value) }); }
                        }

                        DesktopTextField {
                            objectName: "downloadBitrate"
                            width: Math.min(240, parent.width)
                            visible: root.described.rateMode === "bitrate"
                            label: "Average bitrate in Mbps"
                            inputMethodHints: Qt.ImhFormattedNumbersOnly
                            text: root.form.bitrateText
                            onTextChanged: if (root.choices && text !== root.form.bitrateText) root.change({ bitrateText: text })
                            onAccepted: root.start()
                        }

                        DesktopTextField {
                            objectName: "downloadSize"
                            width: Math.min(240, parent.width)
                            visible: root.described.rateMode === "size"
                            label: "Target size in GB"
                            inputMethodHints: Qt.ImhFormattedNumbersOnly
                            text: root.form.sizeText
                            onTextChanged: if (root.choices && text !== root.form.sizeText) root.change({ sizeText: text })
                            onAccepted: root.start()
                        }

                        Divider {}

                        Column {
                            width: parent.width
                            spacing: 8

                            DesktopText {
                                width: parent.width
                                text: "Audio"
                                heading: true
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                id: audioRepeater
                                model: root.audioTracks
                                delegate: Choice {
                                    objectName: "downloadAudio-" + modelData.streamIndex
                                    width: parent.width
                                    text: modelData.label
                                    chosen: root.audioStreams.indexOf(modelData.streamIndex) >= 0
                                    onToggled: function(checked) {
                                        const others = root.audioStreams.filter(stream => stream !== modelData.streamIndex);
                                        root.change({ audioStreams: checked ? others.concat([modelData.streamIndex]) : others });
                                    }
                                }
                            }

                            Note {
                                visible: root.audioTracks.length === 0
                                text: "The video has no audio track."
                            }
                        }

                        Column {
                            width: parent.width
                            visible: root.burnInTracks.length > 0
                            spacing: 8

                            DesktopText {
                                width: parent.width
                                text: "Subtitles in the file"
                                heading: true
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                id: subtitleRepeater
                                model: root.subtitleTracks
                                delegate: Choice {
                                    objectName: "downloadSubtitle-" + modelData.key
                                    width: parent.width
                                    text: modelData.label
                                    chosen: root.subtitles.indexOf(modelData.key) >= 0
                                    onToggled: function(checked) {
                                        const others = root.subtitles.filter(key => key !== modelData.key);
                                        root.change({ subtitles: checked ? others.concat([modelData.key]) : others });
                                    }
                                }
                            }

                            RefusedChoices { lines: root.described.subtitleTracksNotes }

                            ChoiceList {
                                objectName: "downloadBurnIn"
                                width: parent.width
                                label: "Burn in a subtitle"
                                options: root.burnInTracks
                                chosen: root.form.burnInSubtitle
                                onOptionSelected: function(value) { root.change({ burnInSubtitle: value }); }
                            }

                            Note {
                                objectName: "downloadBurnInNote"
                                text: "It becomes part of the picture and cannot be turned off."
                            }
                        }
                    }

                    Divider {}

                    Column {
                        width: parent.width
                        spacing: 4

                        DesktopErrorText {
                            objectName: "downloadEstimate"
                            width: parent.width
                            visible: root.estimateState !== "idle"
                            text: root.estimateState === "error" ? estimate.errorMessage : root.estimated ? root.estimated.text : ""
                            failed: root.estimateState === "error"
                            color: failed ? DesktopTheme.color.destructive : DesktopTheme.color.popoverForeground
                        }

                        Note {
                            objectName: "downloadEstimateQuality"
                            visible: text.length > 0
                            text: root.estimated ? root.estimated.qualityText : ""
                        }

                        DesktopText {
                            objectName: "downloadSpaceWarning"
                            width: parent.width
                            visible: root.otherDeviceId.length === 0 && text.length > 0
                            text: root.estimated ? root.estimated.spaceText : ""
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
                            onClicked: estimate.retry()
                        }
                    }

                    Divider {}

                    PresetPicker {
                        id: presetPicker
                        width: parent.width
                        client: root.client
                        active: root.visible
                        otherDeviceId: root.otherDeviceId
                        choices: root.described.presetChoices
                        activeId: root.presetId
                        onApplied: function(preset) {
                            root.errorText = "";
                            root.describe({ form: root.form, preset: preset });
                        }
                        onSaved: function(preset) { root.change({ presetId: preset.id }); }
                        onRemoved: function(id) { if (root.presetId === id) root.change({}); }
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

            DesktopErrorText {
                objectName: "downloadError"
                width: parent.width - 40
                visible: text.length > 0
                text: root.errorText || root.described.problem
            }

            Row {
                x: parent.width - width - 20
                spacing: 8

                DesktopButton {
                    id: cancelButton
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
