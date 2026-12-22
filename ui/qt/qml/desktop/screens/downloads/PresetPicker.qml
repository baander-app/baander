import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The download presets of one device: use, rename, make the default, delete, and save the dialog's choices. */
Column {
    id: root
    property DownloadRequests requests: null
    /** The device whose presets are shown; empty for this computer. */
    property string otherDeviceId: ""
    /** The choices a new preset saves; null while they cannot be saved. */
    property var choices: null
    /** The preset the dialog uses now. */
    property string activeId: ""

    property var presets: []
    /** The list's model; a changed preset keeps its row and the keyboard focus in it. */
    property var presetIds: []
    /** `loading`, `ready` or `error`. */
    property string listState: "ready"
    property bool busy: false
    property string editingId: ""
    property string actionError: ""
    property int serial: 0

    readonly property string deviceId: root.otherDeviceId || (root.requests ? root.requests.deviceId : "")
    readonly property alias repeater: presetRepeater

    signal applied(var preset)
    signal saved(var preset)
    signal removed(string id)

    spacing: 8

    onPresetsChanged: {
        const ids = root.presets.map(preset => String(preset.id));
        if (ids.join() !== root.presetIds.join()) root.presetIds = ids;
    }

    /** Reads the presets, and for this computer the account's devices first. */
    function load() {
        const serial = ++root.serial;
        root.presets = [];
        root.editingId = "";
        root.actionError = "";
        root.listState = "loading";
        if (root.otherDeviceId.length > 0) {
            root.loadPresets(serial);
            return;
        }
        root.requests.loadDevices(function(response) {
            if (serial !== root.serial) return;
            if (!root.requests.http.ok(response)) root.listState = "error";
            // A computer that is not registered yet has no presets.
            else if (root.deviceId.length === 0) root.listState = "ready";
            else root.loadPresets(serial);
        });
    }

    function loadPresets(serial) {
        root.requests.http.get(root.requests.presetsPath(root.deviceId), {}, function(response) {
            if (serial !== root.serial) return;
            if (root.requests.http.ok(response)) root.presets = root.requests.http.arrayOf(root.requests.http.payload(response));
            root.listState = root.requests.http.ok(response) ? "ready" : "error";
        });
    }

    function path(preset) {
        return root.requests.presetsPath(root.deviceId) + "/" + encodeURIComponent(preset.id);
    }

    /** Puts a saved preset into the list; the server keeps one default per device. */
    function adopt(preset) {
        const known = root.presets.some(entry => entry.id === preset.id);
        const next = root.presets.map(entry => entry.id === preset.id ? preset
            : (preset.isDefault ? Object.assign({}, entry, { isDefault: false }) : entry));
        root.presets = known ? next : next.concat([preset]);
    }

    function save() {
        const name = nameField.text.trim();
        if (root.busy || name.length === 0 || root.choices === null) return;
        root.busy = true;
        nameField.errorText = "";
        const body = { name: name, isDefault: defaultBox.checked, choices: root.choices };
        const send = function(deviceId) {
            if (deviceId.length === 0) {
                root.busy = false;
                nameField.errorText = "Could not register this computer for downloads. Try again.";
                return;
            }
            root.requests.http.post(root.requests.presetsPath(deviceId), body, function(response) {
                root.busy = false;
                if (!root.requests.http.ok(response)) {
                    nameField.errorText = DownloadText.failure(response, "Could not save the preset. Try again.");
                    return;
                }
                nameField.text = "";
                defaultBox.checked = false;
                const preset = root.requests.http.payload(response);
                root.adopt(preset);
                root.saved(preset);
            });
        };
        if (root.otherDeviceId.length > 0) send(root.otherDeviceId);
        else root.requests.withDevice(send);
    }

    /** `failed` takes the message of a refused change. */
    function update(preset, change, failed) {
        if (root.busy) return;
        root.busy = true;
        root.actionError = "";
        root.requests.http.patch(root.path(preset), change, function(response) {
            root.busy = false;
            if (!root.requests.http.ok(response)) {
                failed(DownloadText.failure(response, "Could not change the preset. Try again."));
                return;
            }
            root.editingId = "";
            root.adopt(root.requests.http.payload(response));
        });
    }

    function remove(preset) {
        if (root.busy) return;
        root.busy = true;
        root.actionError = "";
        root.requests.http.remove(root.path(preset), function(response) {
            root.busy = false;
            if (!root.requests.http.ok(response) && response.status !== 404) {
                root.actionError = DownloadText.failure(response, "Could not delete the preset. Try again.");
                return;
            }
            root.presets = root.presets.filter(entry => entry.id !== preset.id);
            root.removed(String(preset.id));
        });
    }

    DesktopText {
        width: parent.width
        text: root.otherDeviceId.length > 0 ? "Presets of that device" : "Presets of this computer"
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    DesktopText {
        objectName: "presetStatus"
        width: parent.width
        visible: text.length > 0
        text: {
            if (root.actionError.length > 0) return root.actionError;
            if (root.listState === "loading") return "Loading presets…";
            if (root.listState === "error") return "Could not load the presets.";
            return root.presets.length === 0 ? "No presets saved yet." : "";
        }
        typeRole: DesktopTheme.text.bodySm
        color: root.actionError.length > 0 || root.listState === "error"
            ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    DesktopButton {
        objectName: "presetReload"
        visible: root.listState === "error"
        text: "Load presets again"
        size: "sm"
        variant: "ghost"
        onClicked: root.load()
    }

    Repeater {
        id: presetRepeater
        model: root.presetIds

        delegate: Column {
            id: row
            readonly property var preset: root.presets.find(entry => entry.id === modelData)
                || ({ id: "", name: "", isDefault: false })
            readonly property bool editing: root.editingId === preset.id
            objectName: "preset-" + modelData
            width: root.width
            spacing: 6

            function saveName() {
                const name = renameField.text.trim();
                if (name.length > 0) root.update(row.preset, { name: name }, message => renameField.errorText = message);
            }

            onEditingChanged: if (editing) {
                renameField.text = preset.name;
                renameField.errorText = "";
                renameField.focusInput();
            }

            Flow {
                width: parent.width
                visible: !row.editing
                spacing: 4

                DesktopButton {
                    objectName: "presetUse"
                    text: row.preset.name + (row.preset.isDefault ? " · default" : "")
                    size: "sm"
                    variant: root.activeId === row.preset.id ? "primary" : "secondary"
                    onClicked: root.applied(row.preset)
                }

                DesktopButton {
                    objectName: "presetRename"
                    text: "Rename"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.busy
                    Accessible.name: "Rename " + row.preset.name
                    onClicked: root.editingId = row.preset.id
                }

                DesktopButton {
                    objectName: "presetDefault"
                    text: row.preset.isDefault ? "Remove default" : "Make default"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.busy
                    Accessible.name: text + ": " + row.preset.name
                    onClicked: root.update(row.preset, { isDefault: !row.preset.isDefault }, message => root.actionError = message)
                }

                DesktopButton {
                    objectName: "presetDelete"
                    text: "Delete"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.busy
                    Accessible.name: "Delete " + row.preset.name
                    onClicked: root.remove(row.preset)
                }
            }

            DesktopTextField {
                id: renameField
                objectName: "presetRenameField"
                width: parent.width
                visible: row.editing
                label: "New name"
                maximumLength: 64
                onAccepted: row.saveName()
            }

            Row {
                visible: row.editing
                spacing: 4

                DesktopButton {
                    objectName: "presetRenameSave"
                    text: "Save name"
                    size: "sm"
                    variant: "secondary"
                    enabled: !root.busy && renameField.text.trim().length > 0
                    onClicked: row.saveName()
                }

                DesktopButton {
                    text: "Cancel"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.editingId = ""
                }
            }
        }
    }

    DesktopTextField {
        id: nameField
        objectName: "presetName"
        width: parent.width
        label: "Save these choices as a preset"
        placeholderText: "Preset name"
        maximumLength: 64
        onTextChanged: nameField.errorText = ""
        onAccepted: root.save()
    }

    DesktopCheckBox {
        id: defaultBox
        objectName: "presetMakeDefault"
        width: parent.width
        text: "Use it as the default preset"
    }

    DesktopText {
        objectName: "presetUnavailable"
        width: parent.width
        visible: root.choices === null
        text: "A preset holds the choices of a converted file. Complete them to save one."
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    DesktopButton {
        objectName: "presetSave"
        text: "Save preset"
        size: "sm"
        variant: "secondary"
        enabled: !root.busy && root.choices !== null && nameField.text.trim().length > 0
        onClicked: root.save()
    }
}
