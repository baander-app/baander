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

    readonly property alias definitions: definitionsRead.rows
    readonly property alias settings: settingsRead.rows
    /** Rows with a value that is typed but not saved, or that is on its way. */
    property int openEdits: 0

    readonly property bool loading: definitionsRead.loading || settingsRead.loading
    readonly property string loadError: definitionsRead.errorMessage || settingsRead.errorMessage
    readonly property var groups: root._buildGroups(root.definitions)

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    DesktopLiveRead {
        id: definitionsRead
        api: root.effectiveApi
        path: "/api/admin/settings/definitions"
    }

    DesktopLiveRead {
        id: settingsRead
        api: root.effectiveApi
        path: "/api/admin/settings"
        families: ["admin-settings"]
        held: root.openEdits > 0
    }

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
        definitionsRead.load()
        settingsRead.load()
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
                model: definitionsRead.value !== null && settingsRead.value !== null ? root.groups : []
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
                                onEditingChanged: root.openEdits += editing ? 1 : -1
                                onSaved: settingsRead.refresh()
                                Component.onDestruction: if (editing) --root.openEdits
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }
}
