import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The download presets of one device: use, rename, make the default, delete, and save the dialog's choices. */
Column {
    id: root
    property var client: null
    /** Reads the presets, and the account's devices with them, each time it becomes true. */
    property bool active: false
    /** The device whose presets are shown; empty for this computer. */
    property string otherDeviceId: ""
    /** The choices a new preset saves; null while they cannot be saved. */
    property var choices: null
    /** The preset the dialog uses now. */
    property string activeId: ""

    readonly property var presets: list.loading ? [] : list.rows
    readonly property var devices: list.value ? list.value.devices : []
    /** The list's model; a changed preset keeps its row and the keyboard focus in it. */
    property var presetIds: []
    property string editingId: ""
    property string actionError: ""

    readonly property alias busy: actions.busy
    readonly property alias repeater: presetRepeater

    signal applied(var preset)
    signal saved(var preset)
    signal removed(string id)

    spacing: 8

    onPresetsChanged: {
        const ids = root.presets.map(preset => String(preset.id));
        if (ids.join() !== root.presetIds.join()) root.presetIds = ids;
    }

    function save() {
        const name = nameField.text.trim();
        if (root.busy || name.length === 0 || root.choices === null) return;
        nameField.errorText = "";
        const preset = { deviceId: root.otherDeviceId, name: name, isDefault: defaultBox.checked, choices: root.choices };
        actions.call("downloads.savePreset", preset, function(answer) {
            if (!answer.ok) {
                nameField.errorText = answer.error;
                return;
            }
            nameField.text = "";
            defaultBox.checked = false;
            root.saved(answer.value);
        });
    }

    /** `failed` takes the message of a refused change, and `done` is called after one that went well. */
    function update(preset, change, failed, done) {
        if (root.busy) return;
        root.actionError = "";
        actions.call("downloads.changePreset", Object.assign({ deviceId: root.otherDeviceId, presetId: preset.id }, change), function(answer) {
            if (answer.ok) done();
            else failed(answer.error);
        });
    }

    function remove(preset) {
        if (root.busy) return;
        root.actionError = "";
        actions.call("downloads.deletePreset", { deviceId: root.otherDeviceId, presetId: preset.id }, function(answer) {
            if (answer.ok) root.removed(preset.id);
            else root.actionError = answer.error;
        });
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: list
        client: root.client
        name: "downloads.presets"
        parameters: ({ deviceId: root.otherDeviceId })
        active: root.active
        onLoadingChanged: if (list.loading) {
            root.editingId = "";
            root.actionError = "";
        }
    }

    DesktopText {
        width: parent.width
        text: root.otherDeviceId.length > 0 ? "Presets of that device" : "Presets of this computer"
        heading: true
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    DesktopErrorText {
        objectName: "presetStatus"
        width: parent.width
        text: {
            if (root.actionError.length > 0) return root.actionError;
            if (list.loading) return "Loading presets…";
            if (list.errorMessage.length > 0) return list.errorMessage;
            return list.empty ? "No presets saved yet." : "";
        }
        failed: root.actionError.length > 0 || list.errorMessage.length > 0
    }

    DesktopButton {
        objectName: "presetReload"
        visible: list.errorMessage.length > 0
        text: "Load presets again"
        size: "sm"
        variant: "ghost"
        onClicked: list.retry()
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

            Keys.enabled: row.editing
            Keys.onEscapePressed: if (!root.busy) row.closeRename()

            function saveName() {
                const name = renameField.text.trim();
                if (name.length > 0) root.update(row.preset, { name: name }, message => renameField.errorText = message, row.closeRename);
            }

            function closeRename() { DesktopKeys.closeForm(row, () => renameButton, () => root.editingId = ""); }

            onEditingChanged: if (editing) {
                renameField.text = preset.name;
                renameField.errorText = "";
                renameField.focusInput();
            }

            Flow {
                width: parent.width
                visible: !row.editing
                spacing: 4

                ArrowGroup {}

                DesktopButton {
                    objectName: "presetUse"
                    text: row.preset.name + (row.preset.isDefault ? " · default" : "")
                    size: "sm"
                    twoState: true
                    checked: root.activeId === row.preset.id
                    variant: checked ? "primary" : "secondary"
                    onClicked: root.applied(row.preset)
                }

                DesktopButton {
                    id: renameButton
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
                    onClicked: root.update(row.preset, { isDefault: !row.preset.isDefault }, message => root.actionError = message, () => {})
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
                    onClicked: row.closeRename()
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
