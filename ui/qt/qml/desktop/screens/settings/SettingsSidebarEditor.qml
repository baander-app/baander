import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Per-media sidebar editor. Mirrors the web editor: add/remove/reorder items within sections, save them, reset
 * to the defaults.
 */
Column {
    id: root

    property var store: null
    readonly property var client: root.store ? root.store.client : null
    readonly property alias read: sectionsRead

    property string currentMedia: "music"
    property var sections: []
    readonly property alias loading: sectionsRead.loading
    property bool saving: false
    property bool resetting: false
    readonly property bool loaded: !root.loading && sectionsRead.value !== null
    property bool dirty: false
    /** The account may not see or change this sidebar. */
    property bool unavailable: false
    property string errorMessage: ""
    property string statusMessage: ""
    property var collapsed: ({})
    property string addTargetSectionId: ""
    property string newLabel: ""
    property string newIcon: "home"
    property string newType: "page_link"
    property string newRoute: "/"

    readonly property bool busy: root.loading || root.saving || root.resetting
    readonly property bool canEdit: root.loaded && !root.unavailable && !root.busy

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

    ClientRead {
        id: typesRead
        client: root.client
        name: "library.mediaTypes"
    }

    function mediaOptions() {
        const types = typesRead.value ? typesRead.value.types : []
        return types.map(type => ({ label: helper.labelForMedia(type), value: type }))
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

    function switchMedia(media) {
        if (media === root.currentMedia) {
            if (root.dirty) root.reload()
            return
        }
        root.forget()
        root.currentMedia = media
    }

    function reload() {
        root.forget()
        sectionsRead.retry()
    }

    /** The edits and messages end with what they were about. */
    function forget() {
        root.errorMessage = ""
        root.statusMessage = ""
        root.unavailable = false
        root.dirty = false
        root.addTargetSectionId = ""
    }

    function showAnswer() {
        if (sectionsRead.loading || root.dirty || !sectionsRead.value) return
        root.errorMessage = sectionsRead.errorMessage
        root.unavailable = sectionsRead.denied || sectionsRead.notFound
        root.show(sectionsRead.value.sections)
    }

    function show(sections) {
        // An equal model would build its rows again.
        if (JSON.stringify(root.sections) !== JSON.stringify(sections)) root.sections = sections
        root.dirty = false
        if (sections.length > 0 && root.sectionById(root.addTargetSectionId) === null) {
            root.addTargetSectionId = String(sections[0].id)
        }
    }

    function save() {
        if (root.unavailable || root.busy) return
        root.saving = true
        root.send("sidebar.save", { mediaType: root.currentMedia, sections: root.sections }, "Sidebar saved.")
    }

    function resetToDefaults() {
        if (root.busy) return
        root.resetting = true
        root.send("sidebar.reset", { mediaType: root.currentMedia }, "Sidebar reset to defaults.")
    }

    function send(name, parameters, status) {
        root.errorMessage = ""
        root.statusMessage = ""
        actions.call(name, parameters, reply => {
            if (root.currentMedia === parameters.mediaType) {
                if (reply.ok) {
                    root.show(reply.value.sections)
                    root.unavailable = false
                    root.statusMessage = status
                } else {
                    root.unavailable = root.unavailable || reply.status === 403 || reply.status === 404
                    root.errorMessage = reply.error
                }
            }
            root.saving = false
            root.resetting = false
        })
    }

    function addItem(sectionId, item) {
        let added = false
        actions.call("sidebar.addItem", { sections: root.sections, sectionId: sectionId, item: item }, reply => {
            added = reply.ok
            root.errorMessage = reply.error
            if (!reply.ok) return
            root.replaceSections(reply.value.sections)
            if (sectionId) root.addTargetSectionId = String(sectionId)
        })
        return added
    }

    function removeItem(sectionId, index) {
        const next = JSON.parse(JSON.stringify(root.sections))
        for (let i = 0; i < next.length; ++i) {
            if (String(next[i].id) !== String(sectionId)) continue
            if (index < 0 || index >= next[i].items.length) return
            next[i].items.splice(index, 1)
            root.replaceSections(next)
            return
        }
    }

    function moveItem(sectionId, index, delta) {
        const next = JSON.parse(JSON.stringify(root.sections))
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
        const added = root.addItem(root.addTargetSectionId, {
            type: String(newTypeCombo.value || "page_link"),
            label: newLabelField.text,
            icon: String(newIconCombo.value || "home"),
            route: newRouteField.text
        })
        if (!added) return
        newLabelField.text = ""
        newRouteField.text = "/"
        root.newLabel = ""
        root.newRoute = "/"
        root.newType = String(newTypeCombo.value || "page_link")
        root.newIcon = String(newIconCombo.value || "home")
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: sectionsRead
        client: root.client
        name: "sidebar.sections"
        parameters: ({ mediaType: root.currentMedia })
        held: root.dirty || root.saving || root.resetting
        onChanged: root.showAnswer()
        onLoadingChanged: root.showAnswer()
    }

    Component.onCompleted: mediaCombo.value = root.currentMedia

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
                text: "Customize sidebar"
                heading: true
                typeRole: DesktopTheme.text.body
                fontWeight: 500
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Choose what the sidebar lists for each media type, and in which order. A change also applies to the web app."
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
                    accessibleName: "Media type"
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

            DesktopErrorText {
                id: errorLabel
                objectName: "settingsSidebarError"
                width: parent.width
                text: root.errorMessage
                typeRole: DesktopTheme.text.caption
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

                ArrowGroup {}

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
                                    Accessible.expandable: true
                                    Accessible.expanded: !sectionCollapsed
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
                                    Accessible.name: "Add an item to " + root.sectionLabelFor(section.id)
                                    variant: "ghost"
                                    size: "sm"
                                    enabled: root.canEdit
                                    onClicked: {
                                        root.addTargetSectionId = String(section.id)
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

                                            DesktopIconButton {
                                                id: moveUp
                                                objectName: "settingsSidebarMoveUp-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                iconName: "chevron-up"
                                                tooltip: "Move up"
                                                accessibleName: "Move " + String(item.label || "") + " up"
                                                variant: "ghost"
                                                size: "iconSm"
                                                enabled: root.canEdit && index > 0
                                                onClicked: root.moveItem(section.id, index, -1)
                                            }

                                            DesktopIconButton {
                                                id: moveDown
                                                objectName: "settingsSidebarMoveDown-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                iconName: "chevron-down"
                                                tooltip: "Move down"
                                                accessibleName: "Move " + String(item.label || "") + " down"
                                                variant: "ghost"
                                                size: "iconSm"
                                                enabled: root.canEdit && index < items.length - 1
                                                onClicked: root.moveItem(section.id, index, 1)
                                            }

                                            DesktopButton {
                                                id: removeButton
                                                objectName: "settingsSidebarRemove-" + String(item.id || index)
                                                Layout.alignment: Qt.AlignVCenter
                                                text: "Remove"
                                                Accessible.name: "Remove " + String(item.label || "")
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
                        heading: true
                        typeRole: DesktopTheme.text.bodySm
                        fontWeight: 500
                        color: DesktopTheme.color.foreground
                    }

                    DesktopComboBox {
                        id: targetSectionCombo
                        objectName: "settingsSidebarTargetSection"
                        accessibleName: "Section"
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
                        onAccepted: root.addItemFromForm()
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
                            accessibleName: "Item type"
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
                            accessibleName: "Item icon"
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
