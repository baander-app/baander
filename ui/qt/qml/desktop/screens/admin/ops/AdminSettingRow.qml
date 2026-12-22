import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One server-wide setting row with its control, save and reset actions. */
Rectangle {
    id: root

    property var api: null
    property var definition: ({})
    property var setting: null
    property bool canEdit: false

    readonly property string settingKey: String(root.definition.key || "")
    readonly property string settingType: String(root.definition.type || "string")
    readonly property var effectiveSetting: {
        if (root.setting !== null && root.setting !== undefined) return root.setting
        return root.definition.default !== undefined ? root.definition.default : null
    }
    property var currentValue: root.setting && root.setting.value !== undefined ? root.setting.value : root.definition.default
    property bool explicitNow: !!(root.setting && root.setting.isExplicit)
    property bool storedValueValid: !(root.setting && root.setting.storedValueValid === false)
    property string draftText: root.currentValue === null || root.currentValue === undefined ? "" : String(root.currentValue)
    property string errorMessage: ""
    property string statusMessage: ""
    property bool saving: false
    /** The row holds a value that the server does not have. */
    readonly property bool editing: root.saving || root.draftText
        !== (root.currentValue === null || root.currentValue === undefined ? "" : String(root.currentValue))

    /** The server took a value or a reset. */
    signal saved()

    function _api() {
        if (root.api !== null && root.api !== undefined) return root.api
        if (typeof desktopApi !== "undefined") return desktopApi
        return null
    }

    function valueFromResponse(settingArray) {
        if (!Array.isArray(settingArray)) return null
        for (let i = 0; i < settingArray.length; ++i) {
            if (settingArray[i] && String(settingArray[i].key) === root.settingKey) return settingArray[i]
        }
        return null
    }

    function applySettingResource(resource) {
        if (!resource) return
        root.currentValue = resource.value !== undefined ? resource.value : root.definition.default
        root.explicitNow = resource.isExplicit === true
        root.storedValueValid = resource.storedValueValid !== false
        root.draftText = root.currentValue === null || root.currentValue === undefined ? "" : String(root.currentValue)
        if (root.settingType === "boolean" && booleanSwitch) booleanSwitch.checked = root.currentValue === true
        if (root.settingType === "enum" && enumControl) enumControl.value = root.currentValue === null ? "" : String(root.currentValue)
        if ((root.settingType === "integer" || root.settingType === "string") && textControl) textControl.text = root.draftText
    }

    function submitValue(value) {
        if (!root.canEdit) {
            root.errorMessage = "Only super admins can change server settings."
            return
        }
        root.saving = true
        root.errorMessage = ""
        root.statusMessage = ""
        const settings = {}
        settings[root.settingKey] = value
        net.call("PATCH", "/api/admin/settings", { settings: settings }, {}, function(response) {
            root.saving = false
            if (!response || !response.ok) {
                root.errorMessage = "Could not save: " + fmt.apiError(response)
                root.applySettingResource(root.setting)
                return
            }
            const data = fmt.payload(response)
            const updated = root.valueFromResponse(data)
            if (updated) root.applySettingResource(updated)
            else {
                root.currentValue = value
                root.explicitNow = true
                root.draftText = value === null || value === undefined ? "" : String(value)
            }
            root.statusMessage = "Saved."
            root.saved()
        })
    }

    function saveBoolean(value) {
        root.submitValue(value)
    }

    function saveEnum(chosenString) {
        const options = root.definition.options || []
        for (let i = 0; i < options.length; ++i) {
            if (String(options[i].value) === chosenString) {
                root.submitValue(options[i].value)
                return
            }
        }
        root.submitValue(chosenString)
    }

    function saveText() {
        const value = root.settingType === "integer" || root.settingType === "string"
            ? textControl.text : root.draftText
        if (root.settingType === "integer") {
            const trimmed = value.trim()
            if (trimmed.length === 0 || !/^-?\d+$/.test(trimmed)) {
                root.errorMessage = "Enter a whole number."
                return
            }
            const numeric = Number(trimmed)
            if (root.definition.min !== null && root.definition.min !== undefined && numeric < Number(root.definition.min)) {
                root.errorMessage = "Value must be at least " + String(root.definition.min) + "."
                return
            }
            if (root.definition.max !== null && root.definition.max !== undefined && numeric > Number(root.definition.max)) {
                root.errorMessage = "Value must be at most " + String(root.definition.max) + "."
                return
            }
            root.submitValue(numeric)
            return
        }
        root.submitValue(value)
    }

    function resetSetting() {
        if (!root.canEdit) return
        root.saving = true
        root.errorMessage = ""
        root.statusMessage = ""
        net.remove("/api/admin/settings/" + encodeURIComponent(root.settingKey), {}, function(response) {
            root.saving = false
            if (!response || !response.ok) {
                root.errorMessage = "Could not reset: " + fmt.apiError(response)
                return
            }
            const updated = fmt.payload(response)
            if (updated) root.applySettingResource(updated)
            else {
                root.currentValue = root.definition.default
                root.explicitNow = false
                root.draftText = root.currentValue === null || root.currentValue === undefined ? "" : String(root.currentValue)
            }
            root.statusMessage = "Reset to default."
            root.saved()
        })
    }

    OpsApi { id: net; api: root.api }
    OpsFormat { id: fmt }

    onSettingChanged: {
        if (!root.saving) root.applySettingResource(root.setting)
    }
    onDefinitionChanged: {
        if (!root.saving) {
            root.currentValue = root.definition.default
            root.applySettingResource(root.setting)
        }
    }
    Component.onCompleted: root.applySettingResource(root.setting)

    width: parent ? parent.width : 0
    implicitHeight: content.implicitHeight + 20
    height: implicitHeight
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    Column {
        id: content
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 10
        spacing: 8

        Column {
            width: parent.width
            spacing: 2

            DesktopText {
                id: labelText
                width: parent.width
                text: String(root.definition.label || root.settingKey)
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.foreground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Flow {
                width: parent.width
                spacing: 6

                DesktopBadge {
                    visible: root.definition.enforced === false
                    text: "Not yet enforced"
                    variant: "outline"
                }
                DesktopBadge {
                    visible: root.storedValueValid === false
                    text: "Stored value invalid"
                    variant: "warning"
                }
            }

            DesktopText {
                width: parent.width
                text: String(root.definition.description || "")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
            DesktopText {
                width: parent.width
                visible: !root.storedValueValid
                text: "The stored value is no longer allowed; the default applies."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.warning
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        RowLayout {
            width: parent.width
            spacing: 8

            Item {
                Layout.fillWidth: true
                Layout.minimumWidth: 120
                Layout.maximumWidth: 220
                height: 34

                DesktopSwitch {
                    id: booleanSwitch
                    objectName: root.settingType === "boolean" ? "settingSwitch-" + root.settingKey : ""
                    visible: root.settingType === "boolean"
                    anchors.verticalCenter: parent.verticalCenter
                    enabled: root.canEdit && !root.saving
                    checked: root.currentValue === true
                    onToggled: function(checked) { root.saveBoolean(checked) }
                }

                DesktopComboBox {
                    id: enumControl
                    objectName: root.settingType === "enum" ? "settingEnum-" + root.settingKey : ""
                    visible: root.settingType === "enum"
                    width: parent.width
                    enabled: root.canEdit && !root.saving
                    options: {
                        const list = []
                        const options = root.definition.options || []
                        for (let i = 0; i < options.length; ++i) {
                            list.push({ label: String(options[i].label), value: String(options[i].value) })
                        }
                        return list
                    }
                    value: root.currentValue === null || root.currentValue === undefined ? "" : String(root.currentValue)
                    onOptionSelected: function(value) { root.saveEnum(value) }
                }

                DesktopTextField {
                    id: textControl
                    objectName: (root.settingType === "integer" || root.settingType === "string") ? "settingInput-" + root.settingKey : ""
                    visible: root.settingType === "integer" || root.settingType === "string"
                    anchors.fill: parent
                    enabled: root.canEdit && !root.saving
                    text: root.draftText
                    inputMethodHints: root.settingType === "integer" ? Qt.ImhDigitsOnly : Qt.ImhNone
                    onAccepted: root.saveText()

                    Binding {
                        target: textControl
                        property: "text"
                        value: root.draftText
                    }
                }

                Connections {
                    target: textControl.input
                    function onTextChanged() {
                        if (textControl.text !== root.draftText)
                            root.draftText = textControl.text
                    }
                }
            }

            DesktopButton {
                objectName: (root.settingType === "integer" || root.settingType === "string") ? "settingSave-" + root.settingKey : ""
                visible: root.settingType === "integer" || root.settingType === "string"
                Layout.alignment: Qt.AlignVCenter
                text: root.saving ? "Saving..." : "Save"
                size: "sm"
                variant: "secondary"
                enabled: root.canEdit && !root.saving
                onClicked: root.saveText()
            }

            DesktopButton {
                objectName: "settingReset-" + root.settingKey
                visible: root.canEdit
                Layout.alignment: Qt.AlignVCenter
                text: "Reset"
                size: "sm"
                variant: "ghost"
                enabled: root.explicitNow && !root.saving
                onClicked: root.resetSetting()
            }
        }

        DesktopText {
            objectName: "settingError-" + root.settingKey
            width: parent.width
            visible: root.errorMessage.length > 0
            text: root.errorMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            objectName: "settingStatus-" + root.settingKey
            width: parent.width
            visible: root.statusMessage.length > 0 && root.errorMessage.length === 0
            text: root.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

}
