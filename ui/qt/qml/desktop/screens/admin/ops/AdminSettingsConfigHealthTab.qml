import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Configuration health tab: GET /api/debug/config-check grouped results. */
FocusScope {
    id: root
    objectName: "adminSettingsConfigHealthTab"

    property var api: null
    property bool superAuthorized: false

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var results: []
    property var summary: ({})
    property bool loading: false
    property string loadError: ""
    property string lastUpdated: ""

    readonly property var categories: root._buildCategories(root.results)
    readonly property bool allPassed: Number(root.summary.errors || 0) === 0 && Number(root.summary.warnings || 0) === 0

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: if (root.superAuthorized) root.loadConfigCheck()

    function _buildCategories(resultList) {
        const env = []
        const framework = []
        const list = Array.isArray(resultList) ? resultList : []
        for (let i = 0; i < list.length; ++i) {
            const r = list[i] || ({})
            const component = String(r.component || "")
            if (component.indexOf("env") === 0 || component === "app_secret"
                    || component === "oauth_keys" || component === "api_keys") {
                env.push(r)
            } else {
                framework.push(r)
            }
        }
        const out = []
        if (env.length > 0) out.push({ category: "Environment Variables", results: env })
        if (framework.length > 0) out.push({ category: "Framework Config", results: framework })
        return out
    }

    function loadConfigCheck() {
        if (!root.superAuthorized) {
            root.loadError = "Configuration health is available to super administrators only."
            return
        }
        root.loading = true
        root.loadError = ""
        net.get("/api/debug/config-check", {}, function(response) {
            root.loading = false
            if (!response || !response.ok) {
                root.loadError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.results = Array.isArray(data.results) ? data.results : []
            root.summary = data.summary && typeof data.summary === "object" ? data.summary : ({})
            root.lastUpdated = fmt.time(new Date().toISOString())
        })
    }

    function statusLabel(result) {
        if (!result) return "N/A"
        const status = String(result.status || "")
        const severity = result.details ? String(result.details.severity || "") : ""
        if (status === "healthy") return "OK"
        if (severity === "error" || status === "unhealthy") return "FAIL"
        if (severity === "warning") return "WARN"
        return "N/A"
    }

    function statusVariant(result) {
        const label = statusLabel(result)
        if (label === "OK") return "success"
        if (label === "FAIL") return "danger"
        if (label === "WARN") return "warning"
        return "default"
    }

    DesktopEmptyState {
        anchors.centerIn: parent
        width: Math.min(parent.width - 48, 460)
        visible: !root.superAuthorized
        iconName: "shield"
        title: "Super admin access required"
        description: "Configuration health is available to super administrators only."
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: root.superAuthorized

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "configHealthRerun"
                    text: root.loading ? "Running..." : "Re-run checks"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    enabled: !root.loading
                    onClicked: root.loadConfigCheck()
                }
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Running configuration checks..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "configHealthError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Failed to load configuration check: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadConfigCheck()
            }

            Column {
                width: parent.width
                spacing: 8
                visible: !root.loading && root.loadError.length === 0 && root.results.length > 0

                OpsNotice {
                    objectName: "configHealthAllPassed"
                    width: parent.width
                    visible: root.allPassed
                    text: root.allPassed ? "All " + String(root.summary.passed || 0) + " configuration checks passed." : ""
                    kind: "success"
                }

                Flow {
                    width: parent.width
                    spacing: 8
                    visible: !root.allPassed
                    OpsNotice {
                        width: Math.min(parent.width, (parent.width - 8) / 2)
                        visible: Number(root.summary.errors || 0) > 0
                        text: Number(root.summary.errors || 0) > 0
                            ? String(root.summary.errors) + (Number(root.summary.errors) === 1 ? " error" : " errors") : ""
                        kind: "error"
                    }
                    OpsNotice {
                        width: Math.min(parent.width, (parent.width - 8) / 2)
                        visible: Number(root.summary.warnings || 0) > 0
                        text: Number(root.summary.warnings || 0) > 0
                            ? String(root.summary.warnings) + (Number(root.summary.warnings) === 1 ? " warning" : " warnings") : ""
                        kind: "warning"
                    }
                    OpsNotice {
                        width: Math.min(parent.width, (parent.width - 8) / 2)
                        visible: Number(root.summary.passed || 0) > 0
                        text: Number(root.summary.passed || 0) > 0 ? String(root.summary.passed) + " passed" : ""
                        kind: "success"
                    }
                }
            }

            DesktopText {
                width: parent.width
                visible: !root.loading && root.loadError.length === 0 && root.results.length === 0
                text: "No configuration checks returned."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            GridLayout {
                width: parent.width
                columns: Math.max(1, Math.min(root.categories.length, Math.floor(width / 260)))
                columnSpacing: 12
                rowSpacing: 12
                visible: !root.loading && root.loadError.length === 0

                Repeater {
                    model: root.categories
                    delegate: DesktopCard {
                        objectName: "configHealthCategory-" + String(modelData.category)
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignTop
                        title: String(modelData.category)

                        Column {
                            width: parent.width
                            spacing: 8
                            Repeater {
                                model: modelData.results
                                delegate: Rectangle {
                                    width: parent.width
                                    implicitHeight: checkColumn.implicitHeight + 14
                                    height: implicitHeight
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.secondary

                                    Column {
                                        id: checkColumn
                                        anchors.left: parent.left
                                        anchors.right: parent.right
                                        anchors.top: parent.top
                                        anchors.margins: 8
                                        spacing: 2

                                        Row {
                                            width: parent.width
                                            spacing: 8
                                            DesktopText {
                                                width: parent.width - 70
                                                text: String(modelData.component || "")
                                                typeRole: DesktopTheme.text.bodySm
                                                mono: true
                                                color: DesktopTheme.color.foreground
                                                elide: Text.ElideRight
                                            }
                                            DesktopBadge {
                                                text: root.statusLabel(modelData)
                                                variant: root.statusVariant(modelData)
                                            }
                                        }
                                        DesktopText {
                                            width: parent.width
                                            visible: !!(modelData.details && modelData.details.message)
                                            text: modelData.details && modelData.details.message ? String(modelData.details.message) : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: root.statusLabel(modelData) === "FAIL" ? DesktopTheme.color.destructive
                                                : (root.statusLabel(modelData) === "WARN" ? DesktopTheme.color.warning : DesktopTheme.color.mutedForeground)
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                        DesktopText {
                                            width: parent.width
                                            visible: !!(modelData.details && modelData.details.suggestion)
                                            text: modelData.details && modelData.details.suggestion ? String(modelData.details.suggestion) : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            DesktopText {
                width: parent.width
                visible: root.lastUpdated.length > 0
                text: "Last updated: " + root.lastUpdated
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            Item { width: 1; height: 16 }
        }
    }
}
