import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Storage tab of admin media: storage stats, missing-file check and pruning. */
FocusScope {
    id: root
    objectName: "adminMediaStorageTab"

    property var client: null
    property var router: null
    property bool superAuthorized: false

    readonly property alias stats: statsRead.value
    readonly property alias statsLoading: statsRead.loading
    readonly property alias statsError: statsRead.errorMessage

    property var missingResult: null
    property bool missingLoading: false
    property string missingError: ""
    property bool showMissing: false

    property bool pruning: false
    property string pruneMessage: ""
    property string pruneKind: "info"
    property bool pruneConfirmOpen: false

    anchors.fill: parent
    focus: false

    ClientRead { id: statsRead; client: root.client; name: "adminMedia.storage" }
    ClientActions { id: actions; client: root.client }

    function checkMissing() {
        if (!root.superAuthorized) {
            root.missingError = "Only super admins can check missing images."
            return
        }
        root.showMissing = true
        root.missingLoading = true
        root.missingError = ""
        actions.call("adminMedia.missingImages", {}, function(answer) {
            root.missingLoading = false
            if (!answer.ok) {
                root.missingError = answer.error
                return
            }
            root.missingResult = answer.value.value
        })
    }

    function askPrune() {
        if (!root.superAuthorized) {
            root.pruneKind = "error"
            root.pruneMessage = "Only super admins can prune missing images."
            return
        }
        root.pruneConfirmOpen = true
    }

    function pruneMissing() {
        root.pruneConfirmOpen = false
        root.pruning = true
        root.pruneMessage = ""
        actions.call("adminMedia.pruneMissing", {}, function(answer) {
            root.pruning = false
            if (!answer.ok) {
                root.pruneKind = "error"
                root.pruneMessage = "Failed to dispatch prune job: " + answer.error
                return
            }
            root.pruneKind = "success"
            root.pruneMessage = answer.value !== null && answer.value.dispatched === true
                ? "Prune job dispatched. Check the Job Monitor for progress."
                : "Prune request accepted."
            root.showMissing = false
            root.missingResult = null
        })
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                width: parent.width
                DesktopText {
                    visible: !root.superAuthorized
                    width: parent.width
                    text: "Only super admins can check or prune missing images."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }
                Item {
                    visible: root.superAuthorized
                    width: parent.width
                    height: DesktopTheme.scaled(34)
                    Row {
                        anchors.right: parent.right
                        spacing: 8
                        DesktopButton {
                            objectName: "mediaCheckMissing"
                            visible: root.superAuthorized
                            text: root.missingLoading ? "Checking..." : "Check Missing"
                            size: "sm"
                            variant: "secondary"
                            enabled: !root.missingLoading
                            onClicked: root.checkMissing()
                        }
                        DesktopButton {
                            objectName: "mediaPruneMissing"
                            visible: root.superAuthorized
                            text: root.pruning ? "Pruning..." : "Prune Missing"
                            size: "sm"
                            variant: "destructive"
                            enabled: !root.pruning
                            onClicked: root.askPrune()
                        }
                    }
                }
            }

            Row {
                visible: root.statsLoading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading storage stats..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "mediaStatsError"
                width: parent.width
                visible: root.statsError.length > 0
                text: root.statsError.length > 0 ? "Failed to load storage stats: " + root.statsError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: statsRead.retry()
            }

            GridLayout {
                width: parent.width
                columns: width >= 520 ? 3 : 2
                columnSpacing: 12
                rowSpacing: 12
                visible: !root.statsLoading && root.statsError.length === 0

                OpsStatCard {
                    objectName: "mediaTotalImagesCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Total Images"
                    value: root.stats ? root.stats.countText : "0"
                }
                OpsStatCard {
                    objectName: "mediaTotalSizeCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Total Size"
                    value: root.stats ? root.stats.sizeText : "0 B"
                }
                OpsStatCard {
                    objectName: "mediaTypesCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Types"
                    value: root.stats ? String(root.stats.byType.length) : "0"
                    sub: root.stats ? root.stats.typesText : ""
                }
            }

            DesktopCard {
                objectName: "mediaStorageByTypeCard"
                width: parent.width
                visible: !root.statsLoading && root.statsError.length === 0 && root.stats !== null
                    && root.stats.byType.length > 0
                title: "Storage by Type"

                Column {
                    width: parent.width
                    spacing: 6
                    Repeater {
                        model: root.stats ? root.stats.byType : []
                        delegate: RowLayout {
                            width: parent.width
                            spacing: 8
                            Accessible.role: Accessible.ListItem
                            Accessible.name: [String(modelData.type || ""), modelData.countText, modelData.sizeText].join(", ")
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: String(modelData.type || "")
                                Accessible.ignored: true
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            DesktopText {
                                Layout.preferredWidth: DesktopTheme.scaled(110)
                                horizontalAlignment: Text.AlignRight
                                text: modelData.countText
                                Accessible.ignored: true
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                            DesktopText {
                                Layout.preferredWidth: DesktopTheme.scaled(100)
                                horizontalAlignment: Text.AlignRight
                                text: modelData.sizeText
                                Accessible.ignored: true
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }

            OpsNotice {
                objectName: "mediaPruneNotice"
                width: parent.width
                text: root.pruneMessage
                kind: root.pruneKind
                actionText: root.pruneKind === "success" ? "Job Monitor" : ""
                onActionActivated: root.router.navigate("/admin?tab=jobs")
            }

            Row {
                visible: root.missingLoading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Checking for missing images..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "mediaMissingError"
                width: parent.width
                visible: root.missingError.length > 0
                text: root.missingError.length > 0 ? "Missing-image check failed: " + root.missingError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.checkMissing()
            }

            DesktopCard {
                objectName: "mediaMissingCard"
                width: parent.width
                visible: root.showMissing && !root.missingLoading && root.missingError.length === 0 && root.missingResult !== null
                title: "Missing images"

                Column {
                    width: parent.width
                    spacing: 6
                    DesktopText {
                        width: parent.width
                        text: root.missingResult ? root.missingResult.text : ""
                        typeRole: DesktopTheme.text.bodySm
                        color: root.missingResult && root.missingResult.anyMissing
                            ? DesktopTheme.color.warning : DesktopTheme.color.success
                    }
                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: root.missingResult && root.missingResult.missingImages ? root.missingResult.missingImages : []
                            delegate: DesktopText {
                                width: parent.width
                                text: String(modelData.path || "") + " (" + String(modelData.type || "") + ")"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideMiddle
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: pruneDialog
        objectName: "mediaPruneDialog"
        title: "Prune missing images?"
        message: "This will delete all image records whose files no longer exist on disk. This action cannot be undone. The job will run asynchronously — check the Job Monitor for progress."
        confirmText: "Confirm"
        danger: true
        onAccepted: root.pruneMissing()
        onRejected: root.pruneConfirmOpen = false
    }

    Connections {
        target: root
        function onPruneConfirmOpenChanged() {
            if (root.pruneConfirmOpen && !pruneDialog.opened) pruneDialog.open()
            else if (!root.pruneConfirmOpen && pruneDialog.opened) pruneDialog.close()
        }
    }
}
