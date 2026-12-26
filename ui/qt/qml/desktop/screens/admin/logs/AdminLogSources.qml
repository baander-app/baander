import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The places that logs are collected from, grouped by service, with the ones the messages are limited to. */
DesktopScrollArea {
    id: root
    /** The live read of the source inventory. */
    property var read: null
    property var chosen: []
    property bool unavailableOpen: false

    signal picked(var chosen)

    readonly property var inventory: root.read.value || ({})
    readonly property var available: root.inventory.available || []
    readonly property var unavailable: root.inventory.unavailable || []

    function toggle(id) {
        root.picked(root.chosen.indexOf(id) >= 0 ? root.chosen.filter(kept => kept !== id) : root.chosen.concat([id]))
    }

    component SourceGroup: Column {
        id: sourceGroup
        property string title: ""
        property var sources: []
        width: parent ? parent.width : 0
        spacing: 2

        DesktopText {
            width: parent.width
            text: sourceGroup.title + " · " + sourceGroup.sources.length + (sourceGroup.sources.length === 1 ? " source" : " sources")
            heading: true
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopRowModel { id: sourceRows; keyField: "id"; items: sourceGroup.sources }

        Repeater {
            model: sourceRows
            delegate: DesktopListRow {
                id: sourceRow
                readonly property var source: JSON.parse(model.json)
                objectName: "logSource-" + source.id
                width: sourceGroup.width
                title: source.label
                subtitle: source.summary
                selected: root.chosen.indexOf(source.id) >= 0
                iconName: selected ? "check" : ""
                onClicked: root.toggle(source.id)

                HoverHandler { id: hover }
                DesktopTooltip {
                    target: sourceRow
                    shown: hover.hovered || sourceRow.activeFocus
                    text: sourceRow.source.description
                }
            }
        }
    }

    Column {
        x: 10
        topPadding: 10
        bottomPadding: 10
        width: parent.width - 20
        spacing: 8

        Row {
            width: parent.width
            DesktopText {
                width: parent.width - allButton.width
                anchors.verticalCenter: parent.verticalCenter
                text: "Sources" + (root.read.value ? " · " + root.inventory.count : "")
                heading: true
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
            DesktopButton {
                id: allButton
                objectName: "logsAllSources"
                text: "All"
                size: "sm"
                variant: "ghost"
                onClicked: root.picked([])
            }
        }

        OpsReadState { width: parent.width; read: root.read; subject: "sources" }

        DesktopText {
            visible: root.inventory.count === 0
            text: "No admitted sources."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Column {
            width: parent.width
            spacing: 8

            ArrowGroup {}

            Repeater {
                model: DesktopRowModel { keyField: "title"; items: root.available }
                delegate: SourceGroup {
                    readonly property var group: JSON.parse(model.json)
                    title: group.title
                    sources: group.sources
                }
            }
        }

        DesktopButton {
            objectName: "logsUnavailableSources"
            visible: root.unavailable.length > 0
            width: parent.width
            text: "Unavailable sources (" + root.inventory.unavailableCount + ")"
            iconName: root.unavailableOpen ? "chevron-up" : "chevron-down"
            alignment: Text.AlignLeft
            size: "sm"
            variant: "ghost"
            Accessible.expandable: true
            Accessible.expanded: root.unavailableOpen
            onClicked: root.unavailableOpen = !root.unavailableOpen
        }

        Column {
            width: parent.width
            spacing: 8

            ArrowGroup {}

            Repeater {
                model: DesktopRowModel { keyField: "title"; items: root.unavailableOpen ? root.unavailable : [] }
                delegate: SourceGroup {
                    readonly property var group: JSON.parse(model.json)
                    title: group.title
                    sources: group.sources
                }
            }
        }

        AdminLogCoverage {
            objectName: "logsSourceCoverage"
            width: parent.width
            complete: root.inventory.complete !== false
            groups: root.inventory.issues || []
        }
    }
}
