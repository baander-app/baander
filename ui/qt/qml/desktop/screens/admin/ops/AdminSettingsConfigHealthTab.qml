import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Configuration health tab: the results of the server's configuration check in groups. */
FocusScope {
    id: root
    objectName: "adminSettingsConfigHealthTab"

    property var client: null
    property bool superAuthorized: false

    readonly property var results: checkRead.value ? checkRead.value.results || [] : []
    readonly property var summary: checkRead.value ? checkRead.value.summary || {} : {}
    readonly property alias loading: checkRead.loading
    readonly property alias loadError: checkRead.errorMessage
    property string lastUpdated: ""

    readonly property var categories: checkRead.value ? checkRead.value.categories : []
    readonly property bool allPassed: checkRead.value !== null && checkRead.value.allPassed

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsFormat { id: fmt }

    ClientRead {
        id: checkRead
        client: root.client
        name: root.superAuthorized ? "adminDiagnostics.configuration" : ""
        // A run that finds the same does not change the value.
        onLoadingChanged: if (!checkRead.loading) root.lastUpdated = fmt.time(new Date())
        onChanged: root.lastUpdated = fmt.time(new Date())
    }

    function statusVariant(label) {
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
                    onClicked: checkRead.retry()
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
                onActionActivated: checkRead.retry()
            }

            Column {
                width: parent.width
                spacing: 8
                visible: root.results.length > 0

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
                visible: checkRead.value !== null && root.results.length === 0
                text: "No configuration checks returned."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            GridLayout {
                width: parent.width
                columns: Math.max(1, Math.min(root.categories.length, Math.floor(width / 260)))
                columnSpacing: 12
                rowSpacing: 12
                visible: root.results.length > 0

                Repeater {
                    model: root.categories
                    delegate: DesktopCard {
                        objectName: "configHealthCategory-" + modelData.title
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignTop
                        title: modelData.title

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
                                                text: modelData.outcome
                                                variant: root.statusVariant(modelData.outcome)
                                            }
                                        }
                                        DesktopText {
                                            width: parent.width
                                            visible: !!(modelData.details && modelData.details.message)
                                            text: modelData.details && modelData.details.message ? String(modelData.details.message) : ""
                                            typeRole: DesktopTheme.text.caption
                                            color: modelData.outcome === "FAIL" ? DesktopTheme.color.destructive
                                                : (modelData.outcome === "WARN" ? DesktopTheme.color.warning : DesktopTheme.color.mutedForeground)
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
