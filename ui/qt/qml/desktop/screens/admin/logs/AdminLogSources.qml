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
    readonly property var sources: root.inventory.items || []
    readonly property var available: root.groupsOf(root.sources.filter(source => source.available !== false))
    readonly property var unavailable: root.groupsOf(root.sources.filter(source => source.available === false))
    readonly property var issues: {
        const groups = []
        const reasons = root.inventory.coverage ? root.inventory.coverage.reasons || [] : []
        if (reasons.length > 0) groups.push({ title: "Source inventory", reasons: reasons })
        for (const node of root.inventory.nodes || []) {
            if (node.status === "unreachable") groups.push({ title: "Collection host: " + node.id, reasons: ["This host is unreachable."] })
        }
        for (const source of root.sources) {
            if (source.issues && source.issues.length > 0) {
                groups.push({ title: root.labelOf(source) + " · " + source.node + " · " + source.name, reasons: source.issues })
            }
        }
        return groups
    }

    readonly property var serviceTitles: ({
        "execution": "Execution workers", "control": "Control workers", "web": "Web application logs", "app": "Application container",
        "gateway": "Gateway", "postgres": "PostgreSQL", "redis": "Redis", "pooler": "Database connection pool",
        "pooler-credentials": "Pool credentials", "vite": "Frontend development server", "nginx": "Frontend web server", "docker": "Docker"
    })
    readonly property var fileKinds: ["file", "archive", "gzip", "zip"]

    OpsFormat { id: fmt }

    function groupOf(source) {
        if (source.kind === "collector") return "Log collector"
        const service = (source.service || "").trim()
        if (service.length > 0) return root.serviceTitles[service] || service
        if (source.kind === "container") return "Containers"
        return root.fileKinds.indexOf(source.kind) >= 0 ? "Log files" : "Other log sources"
    }

    function groupsOf(sources) {
        const groups = {}
        for (const source of sources) {
            const title = root.groupOf(source)
            if (!groups[title]) groups[title] = []
            groups[title].push(source)
        }
        return Object.keys(groups).sort((a, b) => a.localeCompare(b)).map(title => ({ title: title, sources: groups[title] }))
    }

    function baseName(path) { return path.replace(/\\/g, "/").split("/").pop() || path }

    function isDockerDaemon(source) {
        return source.service === "docker"
            && (source.kind === "daemon" || (source.kind === "collector" && source.name.endsWith(":docker")))
    }

    function labelOf(source) {
        const shortId = "ID " + source.id.slice(-8)
        if (root.isDockerDaemon(source)) return "Docker daemon"
        if (source.kind === "collector") return "Final collection check"
        if (source.kind === "daemon") return "Log daemon"
        if (source.kind === "container") {
            const named = /:container:([a-f0-9]{12,64})$/i.exec(source.name)
            const id = source.container ? source.container.slice(0, 8) : (named ? named[1].slice(0, 8) : "")
            const stream = source.stream === "stdout" ? "Standard output"
                : (source.stream === "stderr" ? "Standard error" : "Container")
            return id.length > 0 ? stream + " " + id : "Container log · " + shortId
        }
        if (root.fileKinds.indexOf(source.kind) < 0) return "Log source · " + shortId
        // Rotated files of one name are told apart by the hashed folder that holds them.
        const folders = (source.archive || source.name).replace(/\\/g, "/").split("/").slice(0, -1).reverse()
        const folder = folders.find(name => /^[a-f0-9]{16,64}$/i.test(name))
        return root.baseName(source.member || source.archive || source.name) + " · "
            + (folder ? "Folder " + folder.slice(0, 8) : shortId)
    }

    function statusOf(source) {
        if (source.available === false) return source.retainedFrom ? "Unavailable · retained logs" : "Unavailable"
        switch (source.status) {
        case "gap": return "History incomplete"
        case "following": return "Collecting logs"
        case "catching_up": return "Collecting earlier logs"
        case "archived": return "Retained archive"
        case "ready": return "Ready to collect"
        case "error": return "Collection error"
        default: return "Status unknown"
        }
    }

    function summaryOf(source) {
        const status = root.statusOf(source)
        if (root.isDockerDaemon(source)) return status
        if (source.kind === "collector") {
            const target = /:checkpoint:([a-f0-9]{12,64})$/i.exec(source.name)
            return target ? "Container " + target[1].slice(0, 8) + " · Failed" : "Collection failed · ID " + source.id.slice(-8)
        }
        if (source.member) return status + " · " + (source.archive ? root.baseName(source.archive) : "Archive member")
        if (source.kind === "file") return "Log file · " + status
        return root.fileKinds.indexOf(source.kind) >= 0 ? "Compressed log · " + status : status
    }

    function describe(source) {
        const lines = [source.name, "Node: " + source.node, "Kind: " + source.kind, "Format: " + source.format,
            "Size: " + fmt.bytes(source.size)]
        const optional = [["Service", "service"], ["Stream", "stream"], ["Container", "container"], ["Archive", "archive"],
            ["Member", "member"], ["Collected", "lastCollectedAt"], ["Retained since", "retainedFrom"], ["Error", "error"]]
        for (const [label, field] of optional) {
            if (source[field]) lines.push(label + ": " + source[field])
        }
        return fmt.safeText(lines.join("\n"))
    }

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
            text: fmt.safeText(sourceGroup.title) + " · " + sourceGroup.sources.length + (sourceGroup.sources.length === 1 ? " source" : " sources")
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
                title: fmt.safeText(root.labelOf(source))
                subtitle: fmt.safeText(root.summaryOf(source))
                selected: root.chosen.indexOf(source.id) >= 0
                iconName: selected ? "check" : ""
                onClicked: root.toggle(source.id)

                HoverHandler { id: hover }
                DesktopTooltip {
                    target: sourceRow
                    shown: hover.hovered || sourceRow.activeFocus
                    text: root.describe(sourceRow.source)
                }
            }
        }
    }

    Column {
        x: 10
        y: 10
        width: parent.width - 20
        spacing: 8

        Row {
            width: parent.width
            DesktopText {
                width: parent.width - allButton.width
                anchors.verticalCenter: parent.verticalCenter
                text: "Sources" + (root.read.value !== null ? " · " + root.sources.length : "")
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
            visible: root.read.value !== null && root.sources.length === 0
            text: "No admitted sources."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            model: DesktopRowModel { keyField: "title"; items: root.available }
            delegate: SourceGroup {
                readonly property var group: JSON.parse(model.json)
                title: group.title
                sources: group.sources
            }
        }

        DesktopButton {
            objectName: "logsUnavailableSources"
            visible: root.unavailable.length > 0
            width: parent.width
            text: "Unavailable sources (" + root.sources.filter(source => source.available === false).length + ")"
            iconName: root.unavailableOpen ? "chevron-up" : "chevron-down"
            alignment: Text.AlignLeft
            size: "sm"
            variant: "ghost"
            onClicked: root.unavailableOpen = !root.unavailableOpen
        }

        Repeater {
            model: DesktopRowModel { keyField: "title"; items: root.unavailableOpen ? root.unavailable : [] }
            delegate: SourceGroup {
                readonly property var group: JSON.parse(model.json)
                title: group.title
                sources: group.sources
            }
        }

        AdminLogCoverage {
            objectName: "logsSourceCoverage"
            width: parent.width
            complete: !root.inventory.coverage || root.inventory.coverage.complete !== false
            groups: root.issues
        }
    }
}
