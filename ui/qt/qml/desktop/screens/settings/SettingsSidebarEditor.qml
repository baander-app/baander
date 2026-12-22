import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Per-media sidebar editor backed by `/api/user/sidebar-config/{mediaType}`. Mirrors the web
 * editor: add/remove/reorder items within sections, save the schema, reset to web defaults.
 */
Column {
    id: root

    property var store: null
    readonly property var api: root.store ? root.store.api : null
    readonly property alias schemaHelper: helper
    readonly property alias liveReload: liveReload

    property string currentMedia: "music"
    property var sections: []
    property bool loading: false
    property bool saving: false
    property bool resetting: false
    property bool loaded: false
    property bool ready: false
    property bool dirty: false
    property bool unavailable: false
    property string errorMessage: ""
    property string statusMessage: ""
    property var collapsed: ({})
    property string addTargetSectionId: ""
    property string newLabel: ""
    property string newIcon: "home"
    property string newType: "page_link"
    property string newRoute: "/"
    property var itemIdCounter: 1
    property var pendingAddSectionId: ""

    readonly property bool busy: root.loading || root.saving || root.resetting
    readonly property bool canEdit: root.loaded && !root.unavailable && root.api !== null
        && root.api !== undefined && !root.busy

    readonly property alias mediaCombo: mediaCombo
    readonly property alias sectionsColumn: sectionsColumn
    readonly property alias mediaSelector: mediaCombo
    readonly property alias saveButton: saveButton
    readonly property alias resetButton: resetButton
    readonly property alias retryButton: retryButton
    readonly property alias statusLabel: statusLabel
    readonly property alias errorLabel: errorLabel
    readonly property alias addItemButton: addItemButton
    readonly property alias newLabelField: newLabelField
    readonly property alias newIconCombo: newIconCombo
    readonly property alias newTypeCombo: newTypeCombo
    readonly property alias newRouteField: newRouteField
    readonly property alias targetSectionCombo: targetSectionCombo
    readonly property alias sectionCombo: targetSectionCombo

    spacing: 12

    SettingsSidebarSchemas {
        id: helper
    }

    function errorText(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error)
        if (response && response.status > 0) return fallback + " (HTTP " + response.status + ")."
        return fallback
    }

    function mediaOptions() {
        const list = []
        for (let i = 0; i < helper.mediaTypes.length; ++i) {
            const value = helper.mediaTypes[i]
            list.push({ label: helper.labelForMedia(value), value: value })
        }
        return list
    }

    function sectionOptions() {
        const list = []
        for (let i = 0; i < root.sections.length; ++i) {
            const section = root.sections[i]
            list.push({ label: String(section.label || section.id), value: String(section.id) })
        }
        return list
    }

    function sectionById(sectionId) {
        for (let i = 0; i < root.sections.length; ++i) {
            if (String(root.sections[i].id) === String(sectionId)) return root.sections[i]
        }
        return null
    }

    function sectionLabelFor(sectionId) {
        const section = root.sectionById(sectionId)
        return section ? String(section.label || section.id) : ""
    }

    function isCollapsed(sectionId) {
        return root.collapsed[String(sectionId)] === true
    }

    function toggleSection(sectionId) {
        const next = {}
        for (const key in root.collapsed) next[key] = root.collapsed[key]
        next[String(sectionId)] = !root.isCollapsed(sectionId)
        root.collapsed = next
    }

    function expandSection(sectionId) {
        const next = {}
        for (const key in root.collapsed) next[key] = root.collapsed[key]
        next[String(sectionId)] = false
        root.collapsed = next
    }

    function replaceSections(next) {
        root.sections = next
        root.dirty = true
        root.statusMessage = ""
    }

    function loadConfig(media) {
        const target = media && helper.mediaTypes.indexOf(media) >= 0 ? media : root.currentMedia
        root.currentMedia = target
        root.loading = true
        root.errorMessage = ""
        root.statusMessage = ""
        root.unavailable = false
        root.dirty = false
        root.loaded = false
        root.addTargetSectionId = ""
        root.pendingAddSectionId = ""
        mediaCombo.value = target
        if (!root.api || typeof root.api.get !== "function") {
            root.loading = false
            root.loaded = true
            root.sections = helper.defaultSections(target)
            root.dirty = false
            if (root.sections.length > 0) root.addTargetSectionId = String(root.sections[0].id)
            return
        }
        root.api.get("/api/user/sidebar-config/" + encodeURIComponent(target), function(response) {
            if (root.currentMedia !== target) return
            root.loading = false
            root.loaded = true
            root.applyConfig(response)
        })
    }

    function applyConfig(response) {
        const refused = liveReload.refused(response)
        let sections
        if (response && response.ok) {
            const schema = response.data && response.data.data ? response.data.data : response.data
            sections = helper.sectionsFromSchema(schema, root.currentMedia)
            root.errorMessage = ""
        } else {
            sections = helper.defaultSections(root.currentMedia)
            root.errorMessage = refused ? "Sidebar access unavailable"
                : root.errorText(response, "Unable to load sidebar configuration.")
        }
        root.unavailable = refused
        if (liveReload.differs(root.sections, sections)) root.sections = sections
        root.dirty = false
        if (root.sections.length > 0 && root.sectionById(root.addTargetSectionId) === null) {
            root.addTargetSectionId = String(root.sections[0].id)
        }
    }

    /** Reads the shown configuration again after a live change; a failed read changes nothing. */
    function refresh(done) {
        const shown = root.sections
        root.api.get("/api/user/sidebar-config/" + encodeURIComponent(root.currentMedia), function(response) {
            const usable = root.sections === shown && !liveReload.held
                && (response.ok || liveReload.refused(response))
            if (usable) root.applyConfig(response)
            done(usable)
        })
    }

    function switchMedia(media) {
        if (media === root.currentMedia && root.loaded && !root.dirty) return
        root.loadConfig(media)
    }

    function reload() {
        root.loadConfig(root.currentMedia)
    }

    function save() {
        if (!root.api || root.unavailable || root.busy) return
        root.saving = true
        root.errorMessage = ""
        root.statusMessage = ""
        const media = root.currentMedia
        root.api.put("/api/user/sidebar-config/" + encodeURIComponent(media), {
            sections: helper.clone(root.sections)
        }, function(response) {
            if (root.currentMedia !== media) return
            root.saving = false
            if (!response || !response.ok) {
                const status = response ? Number(response.status || 0) : 0
                if (status === 403 || status === 404) {
                    root.unavailable = true
                    root.errorMessage = "Sidebar access unavailable"
                } else {
                    root.errorMessage = root.errorText(response, "Unable to save sidebar configuration.")
                }
                return
            }
            const schema = response.data && response.data.data ? response.data.data : null
            if (schema && Array.isArray(schema.sections)) root.sections = helper.clone(schema.sections)
            root.dirty = false
            root.statusMessage = "Sidebar saved."
            root.errorMessage = ""
        })
    }

    function resetToDefaults() {
        if (!root.api || root.busy) return
        root.resetting = true
        root.errorMessage = ""
        root.statusMessage = ""
        const media = root.currentMedia
        const deletePath = "/api/user/sidebar-config/" + encodeURIComponent(media)
        const done = function(response) {
            if (root.currentMedia !== media) return
            root.resetting = false
            if (!response || !response.ok) {
                const status = response ? Number(response.status || 0) : 0
                if (status === 403 || status === 404) {
                    root.unavailable = true
                    root.errorMessage = "Sidebar access unavailable"
                } else {
                    root.errorMessage = root.errorText(response, "Unable to reset sidebar configuration.")
                }
                return
            }
            root.sections = helper.defaultSections(media)
            root.dirty = false
            root.unavailable = false
            root.errorMessage = ""
            root.statusMessage = "Sidebar reset to defaults."
            root.addTargetSectionId = root.sections.length > 0 ? String(root.sections[0].id) : ""
        }
        if (typeof root.api.remove === "function") root.api.remove(deletePath, {}, done)
        else if (typeof root.api.del === "function") root.api.del(deletePath, {}, done)
        else {
            root.resetting = false
            root.errorMessage = "The desktop API bridge is not connected."
        }
    }

    function addItem(sectionId, item) {
        if (!item || String(item.label || "").trim().length === 0) return false
        const next = helper.clone(root.sections)
        let target = null
        for (let i = 0; i < next.length; ++i) {
            if (String(next[i].id) === String(sectionId)) { target = next[i]; break }
        }
        if (!target) return false
        if (!Array.isArray(target.items)) target.items = []
        const type = String(item.type || "page_link")
        const label = String(item.label).trim()
        const icon = String(item.icon || "home")
        const config = item.config && typeof item.config === "object" ? item.config : {}
        if (type === "panel_action") {
            if (config.tab === undefined) config.tab = item.tab ? String(item.tab) : "queue"
        } else if (config.route === undefined) {
            config.route = item.route ? String(item.route) : "/"
        }
        target.items.push({
            id: item.id ? String(item.id) : type + "-custom-" + String(Date.now()) + "-" + String(root.itemIdCounter++),
            type: type,
            label: label,
            icon: icon,
            config: config
        })
        root.replaceSections(next)
        root.addTargetSectionId = String(sectionId)
        return true
    }

    function removeItem(sectionId, index) {
        const next = helper.clone(root.sections)
        for (let i = 0; i < next.length; ++i) {
            if (String(next[i].id) !== String(sectionId)) continue
            if (index < 0 || index >= next[i].items.length) return
            next[i].items.splice(index, 1)
            root.replaceSections(next)
            return
        }
    }

    function moveItem(sectionId, index, delta) {
        const next = helper.clone(root.sections)
        for (let i = 0; i < next.length; ++i) {
            if (String(next[i].id) !== String(sectionId)) continue
            const items = next[i].items
            const target = index + delta
            if (index < 0 || target < 0 || index >= items.length || target >= items.length) return
            const swapped = items[index]
            items[index] = items[target]
            items[target] = swapped
            root.replaceSections(next)
            return
        }
    }

    function addItemFromForm() {
        const label = String(newLabelField.text).trim()
        if (label.length === 0) {
            root.errorMessage = "Enter a label for the new sidebar item."
            return
        }
        const type = String(newTypeCombo.value || "page_link")
        const config = {}
        if (type === "panel_action") {
            config.tab = "queue"
        } else {
            const route = String(newRouteField.text).trim()
            if (route.length === 0) {
                root.errorMessage = "Enter a route for the new sidebar item."
                return
            }
            config.route = route
        }
        const target = root.addTargetSectionId.length > 0
            ? root.addTargetSectionId
            : (root.sections.length > 0 ? String(root.sections[0].id) : "")
        if (target.length === 0) {
            root.errorMessage = "The sidebar has no section to add the item to."
            return
        }
        const added = root.addItem(target, {
            type: type,
            label: label,
            icon: String(newIconCombo.value || "home"),
            config: config
        })
        if (!added) return
        root.errorMessage = ""
        newLabelField.text = ""
        newRouteField.text = "/"
        root.newLabel = ""
        root.newRoute = "/"
        root.newType = type
        root.newIcon = String(newIconCombo.value || "home")
    }

    DesktopLiveReload {
        id: liveReload
        families: ["preferences"]
        held: root.dirty || root.busy
        reload: done => root.refresh(done)
    }

    onApiChanged: if (root.ready) root.reload()
    Component.onCompleted: {
        root.ready = true
        mediaCombo.value = root.currentMedia
        root.loadConfig(root.currentMedia)
    }


    Rectangle {
        width: root.width
        implicitHeight: editorColumn.implicitHeight + 32
        height: implicitHeight
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        Column {
            id: editorColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 10

            DesktopText {
                width: parent.width
                text: "Customize Sidebar"
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Edit the navigation sections and items for each media type. Defaults come from the web sidebar schemas."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            RowLayout {
                width: parent.width
                spacing: 8

                DesktopComboBox {
                    id: mediaCombo
                    objectName: "settingsSidebarMedia"
                    Layout.fillWidth: true
                    Layout.maximumWidth: 220
                    Layout.minimumWidth: 120
                    options: root.mediaOptions()
                    value: root.currentMedia
                    enabled: !root.busy
                    onOptionSelected: function(value) { root.switchMedia(value) }
                }

                DesktopButton {
                    id: retryButton
                    objectName: "settingsSidebarRetry"
                    visible: !root.loading && root.errorMessage.length > 0
                    Layout.alignment: Qt.AlignVCenter
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.reload()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.loading
                text: "Loading sidebar configuration…"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: errorLabel
                objectName: "settingsSidebarError"
                width: parent.width
                visible: root.errorMessage.length > 0
                text: root.errorMessage
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                id: statusLabel
                objectName: "settingsSidebarStatus"
                width: parent.width
                visible: root.statusMessage.length > 0
                text: root.statusMessage
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Column {
                id: sectionsColumn
                width: parent.width
                spacing: 8

                Repeater {
                    id: sectionsRepeater
                    objectName: "settingsSidebarSections"
                    model: root.sections

                    delegate: Rectangle {
                        readonly property var section: modelData
                        readonly property bool sectionCollapsed: root.isCollapsed(section.id)
                        readonly property var items: section.items || []
                        objectName: "settingsSidebarSection-" + String(section.id)
                        width: sectionsColumn.width
                        height: sectionColumn.implicitHeight + 12
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.secondary
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        Column {
                            id: sectionColumn
                            x: 8
                            y: 6
                            width: parent.width - 16
                            spacing: 4

                            RowLayout {
                                width: parent.width
                                spacing: 6

                                DesktopButton {
                                    objectName: "settingsSidebarToggle-" + String(section.id)
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    Layout.alignment: Qt.AlignVCenter
                                    text: root.sectionLabelFor(section.id)
                                    iconName: sectionCollapsed ? "chevron-right" : "chevron-down"
                                    variant: "ghost"
                                    size: "sm"
                                    alignment: Text.AlignLeft
                                    onClicked: root.toggleSection(section.id)
                                }

                                DesktopText {
                                    Layout.alignment: Qt.AlignVCenter
                                    text: String(items.length)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }

                                DesktopButton {
                                    objectName: "settingsSidebarAddTo-" + String(section.id)
                                    Layout.alignment: Qt.AlignVCenter
                                    text: "Add item"
                                    variant: "ghost"
                                    size: "sm"
                                    enabled: root.canEdit
                                    onClicked: {
                                        root.addTargetSectionId = String(section.id)
                                        root.pendingAddSectionId = String(section.id)
                                        root.expandSection(section.id)
                                        if (newLabelField) newLabelField.focusInput()
                                    }
                                }
                            }

                            Column {
                                visible: !sectionCollapsed
                                width: parent.width
                                spacing: 4

                                Repeater {
                                    id: itemsRepeater
                                    model: items

                                    delegate: Rectangle {
                                        readonly property var item: modelData
                                        readonly property string itemRoute: helper.routeForItem(item)
                                        objectName: "settingsSidebarItem-" + String(item.id || index)
                                        width: sectionColumn.width
                                        height: Math.max(32, itemRow.implicitHeight + 8)
                                        radius: DesktopTheme.radius.sm
                                        color: DesktopTheme.color.card
                                        border.width: 1
                                        border.color: DesktopTheme.color.border

                                        RowLayout {
                                            id: itemRow
                                            x: 8
                                            width: parent.width - 16
                                            anchors.verticalCenter: parent.verticalCenter
                                            spacing: 6

                                            DesktopIcon {
                                                Layout.alignment: Qt.AlignVCenter
                                                name: helper.displayIcon(item.icon)
                                                size: 12
                                                tone: "muted"
                                            }

                                            DesktopText {
                                                Layout.fillWidth: true
                                                Layout.minimumWidth: 0
                                                Layout.alignment: Qt.AlignVCenter
                                                text: String(item.label || "")
                                                typeRole: DesktopTheme.text.bodySm
                                                fontWeight: 500
                                                color: DesktopTheme.color.foreground
                                                elide: Text.ElideRight
                                            }

                                            DesktopButton {
                                                id: moveUp
                                                objectName: "settingsSidebarMoveUp-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                text: "^"
                                                variant: "ghost"
                                                size: "sm"
                                                enabled: root.canEdit && index > 0
                                                onClicked: root.moveItem(section.id, index, -1)
                                            }

                                            DesktopButton {
                                                id: moveDown
                                                objectName: "settingsSidebarMoveDown-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                text: "v"
                                                variant: "ghost"
                                                size: "sm"
                                                enabled: root.canEdit && index < items.length - 1
                                                onClicked: root.moveItem(section.id, index, 1)
                                            }

                                            DesktopButton {
                                                id: removeButton
                                                objectName: "settingsSidebarRemove-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                text: "Remove"
                                                variant: "ghost"
                                                size: "sm"
                                                enabled: root.canEdit
                                                onClicked: root.removeItem(section.id, index)
                                            }
                                        }
                                    }
                                }

                                DesktopText {
                                    visible: items.length === 0
                                    text: "No items in this section"
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                            }
                        }
                    }
                }
            }

            // Add item form
            Rectangle {
                width: parent.width
                visible: root.sections.length > 0
                implicitHeight: addColumn.implicitHeight + 24
                height: implicitHeight
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                Column {
                    id: addColumn
                    x: 12
                    y: 12
                    width: parent.width - 24
                    spacing: 6

                    DesktopText {
                        width: parent.width
                        text: "Add item to " + (root.sectionLabelFor(root.addTargetSectionId).length > 0
                            ? root.sectionLabelFor(root.addTargetSectionId) : "sidebar")
                        typeRole: DesktopTheme.text.bodySm
                        fontWeight: 500
                        color: DesktopTheme.color.foreground
                    }

                    DesktopComboBox {
                        id: targetSectionCombo
                        objectName: "settingsSidebarTargetSection"
                        width: Math.min(280, parent.width)
                        options: root.sectionOptions()
                        value: root.addTargetSectionId
                        enabled: root.canEdit
                        onOptionSelected: function(value) { root.addTargetSectionId = value }
                    }

                    DesktopTextField {
                        id: newLabelField
                        objectName: "settingsSidebarNewLabel"
                        width: Math.min(280, parent.width)
                        placeholderText: "Item label"
                        enabled: root.canEdit
                    }

                    Connections {
                        target: newLabelField.input
                        function onTextChanged() { root.newLabel = newLabelField.text }
                    }

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopComboBox {
                            id: newTypeCombo
                            objectName: "settingsSidebarNewType"
                            Layout.fillWidth: true
                            Layout.minimumWidth: 100
                            Layout.preferredWidth: 160
                            options: helper.typeOptions
                            value: root.newType
                            enabled: root.canEdit
                            onOptionSelected: function(value) {
                                root.newType = value
                                root.newRouteField.text = value === "panel_action" ? "" : "/"
                            }
                        }

                        DesktopComboBox {
                            id: newIconCombo
                            objectName: "settingsSidebarNewIcon"
                            Layout.fillWidth: true
                            Layout.minimumWidth: 100
                            Layout.preferredWidth: 160
                            options: helper.iconOptions
                            value: root.newIcon
                            enabled: root.canEdit
                            onOptionSelected: function(value) { root.newIcon = value }
                        }
                    }

                    DesktopTextField {
                        id: newRouteField
                        objectName: "settingsSidebarNewRoute"
                        width: Math.min(280, parent.width)
                        visible: root.newType !== "panel_action"
                        placeholderText: "Route (e.g. /music/albums)"
                        enabled: root.canEdit
                        onAccepted: root.addItemFromForm()
                    }

                    Connections {
                        target: newRouteField.input
                        function onTextChanged() { root.newRoute = newRouteField.text }
                    }

                    DesktopButton {
                        id: addItemButton
                        objectName: "settingsSidebarAddItem"
                        text: "Add item"
                        size: "sm"
                        variant: "secondary"
                        enabled: root.canEdit
                        onClicked: root.addItemFromForm()
                    }
                }
            }

            Row {
                spacing: 8

                DesktopButton {
                    id: resetButton
                    objectName: "settingsSidebarReset"
                    text: root.resetting ? "Resetting…" : "Reset"
                    size: "sm"
                    variant: "ghost"
                    enabled: root.canEdit
                    onClicked: root.resetToDefaults()
                }

                DesktopButton {
                    id: saveButton
                    objectName: "settingsSidebarSave"
                    text: root.saving ? "Saving…" : "Save changes"
                    size: "sm"
                    variant: "primary"
                    enabled: root.canEdit && root.dirty
                    onClicked: root.save()
                }
            }
        }
    }
}
