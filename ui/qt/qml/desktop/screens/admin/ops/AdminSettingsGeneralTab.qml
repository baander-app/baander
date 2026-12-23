import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** General settings tab: server-wide settings grouped by definition group. */
FocusScope {
    id: root
    objectName: "adminSettingsGeneralTab"

    property var client: null
    property bool superAuthorized: false

    readonly property alias settings: settingsRead.rows
    /** Rows with a value that is typed but not saved, or that is on its way. */
    property int openEdits: 0

    readonly property bool loading: definitionsRead.loading || settingsRead.loading
    readonly property string loadError: definitionsRead.errorMessage || settingsRead.errorMessage
    readonly property alias groups: definitionsRead.rows
    readonly property bool loaded: !root.loading && root.loadError.length === 0

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    ClientRead { id: definitionsRead; client: root.client; name: "adminSettings.definitions" }
    ClientRead { id: settingsRead; client: root.client; name: "admin.settings"; held: root.openEdits > 0 }

    function settingForKey(key) {
        for (let i = 0; i < root.settings.length; ++i) {
            if (root.settings[i] && String(root.settings[i].key) === String(key)) return root.settings[i]
        }
        return null
    }

    function loadAll() {
        definitionsRead.retry()
        settingsRead.retry()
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
                visible: root.loaded && root.groups.length === 0
                text: "No server settings are defined."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            Repeater {
                model: root.loaded ? root.groups : []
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
                                client: root.client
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
