import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** General settings tab: server-wide settings grouped by definition group. */
FocusScope {
    id: root
    objectName: "adminSettingsGeneralTab"

    property var api: null
    property bool superAuthorized: false

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var definitions: []
    property var settings: []
    property bool definitionsLoading: false
    property bool settingsLoading: false
    property string definitionsError: ""
    property string settingsError: ""

    readonly property bool loading: definitionsLoading || settingsLoading
    readonly property string loadError: definitionsError.length > 0 ? definitionsError : settingsError
    readonly property var groups: root._buildGroups(root.definitions)

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.loadAll()

    function _buildGroups(definitionList) {
        const map = {}
        const order = []
        const list = Array.isArray(definitionList) ? definitionList : []
        for (let i = 0; i < list.length; ++i) {
            const definition = list[i]
            if (!definition || String(definition.scope || "") !== "system") continue
            const title = String(definition.group || "General")
            if (!map[title]) {
                map[title] = []
                order.push(title)
            }
            map[title].push(definition)
        }
        const result = []
        for (let i = 0; i < order.length; ++i) result.push({ title: order[i], definitions: map[order[i]] })
        return result
    }

    function settingForKey(key) {
        for (let i = 0; i < root.settings.length; ++i) {
            if (root.settings[i] && String(root.settings[i].key) === String(key)) return root.settings[i]
        }
        return null
    }

    function loadAll() {
        loadDefinitions()
        loadSettings()
    }

    function loadDefinitions() {
        root.definitionsLoading = true
        root.definitionsError = ""
        net.get("/api/admin/settings/definitions", {}, function(response) {
            root.definitionsLoading = false
            if (!response || !response.ok) {
                root.definitionsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.definitions = Array.isArray(data) ? data : []
        })
    }

    function loadSettings() {
        root.settingsLoading = true
        root.settingsError = ""
        net.get("/api/admin/settings", {}, function(response) {
            root.settingsLoading = false
            if (!response || !response.ok) {
                root.settingsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.settings = Array.isArray(data) ? data : []
        })
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            OpsNotice {
                objectName: "settingsGeneralSuperNote"
                width: parent.width
                visible: !root.superAuthorized
                text: root.superAuthorized ? "" : "Only super admins can change server settings."
                kind: "info"
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading settings..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "settingsGeneralError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Unable to load settings: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadAll()
            }

            DesktopText {
                width: parent.width
                visible: !root.loading && root.loadError.length === 0 && root.groups.length === 0
                text: "No server settings are defined."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            Repeater {
                model: root.loading || root.loadError.length > 0 ? [] : root.groups
                delegate: DesktopCard {
                    objectName: "settingsGroup-" + String(modelData.title)
                    width: parent.width
                    title: String(modelData.title)

                    Column {
                        width: parent.width
                        spacing: 8
                        Repeater {
                            model: modelData.definitions
                            delegate: AdminSettingRow {
                                width: parent.width
                                api: root.effectiveApi
                                definition: modelData
                                setting: root.settingForKey(modelData.key)
                                canEdit: root.superAuthorized
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }
}
