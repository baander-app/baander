import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Lyrics tab: coverage, sync status and the super-admin bulk fetch action. */
FocusScope {
    id: root
    property var client: null
    property var auth: null

    readonly property var coverage: coverageRead.value
    readonly property bool coverageLoading: coverageRead.loading
    readonly property string coverageError: coverageRead.errorMessage
    readonly property var syncStatus: syncRead.value
    readonly property var latestRun: root.syncStatus ? root.syncStatus.latestRun || null : null
    readonly property bool syncLoading: syncRead.loading
    readonly property string syncError: syncRead.errorMessage
    property bool bulkBusy: false
    property string bulkNotice: ""
    property string bulkError: ""

    property alias fetchButton: fetchButton
    property alias coverageErrorState: coverageErrorState
    property alias syncErrorState: syncErrorState
    property alias coveragePanel: coveragePanel
    property alias syncPanel: syncPanel

    readonly property bool isSuperAdmin: {
        if (!root.auth) return false;
        if (root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    function formatTimestamp(iso) {
        if (!iso) return "Never";
        const date = new Date(iso);
        if (isNaN(date.getTime())) return String(iso);
        return date.toLocaleString();
    }

    /** The colour of an amount, by the code of its fact or of its level. */
    function toneOf(code) {
        if (code === "tracksWithLyrics" || code === "completedJobs" || code === "good") return DesktopTheme.color.success;
        if (code === "tracksWithoutLyrics" || code === "failedJobs" || code === "poor") return DesktopTheme.color.destructive;
        return code === "fair" ? DesktopTheme.color.warning : DesktopTheme.color.foreground;
    }

    ClientRead {
        id: coverageRead
        client: root.client
        name: "admin.lyricsCoverage"
    }
    ClientRead {
        id: syncRead
        client: root.client
        name: "admin.lyricsSync"
    }
    ClientActions { id: actions; client: root.client }

    function loadCoverage() { coverageRead.retry(); }
    function loadSyncStatus() { syncRead.retry(); }

    function triggerBulkFetch() {
        if (root.bulkBusy || !root.isSuperAdmin) return;
        root.bulkBusy = true;
        root.bulkNotice = "";
        root.bulkError = "";
        actions.call("lyrics.fetchMissing", {}, function(answer) {
            root.bulkBusy = false;
            if (!answer.ok) {
                root.bulkError = answer.error;
                return;
            }
            root.bulkNotice = answer.value.message;
            syncRead.refresh();
        });
    }

    component FactRow: RowLayout {
        id: factRow
        property string label: ""
        property string value: ""
        property color tone: DesktopTheme.color.foreground
        width: parent ? parent.width : 0
        spacing: 8

        DesktopText {
            Layout.fillWidth: true
            text: factRow.label
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
        DesktopText {
            Layout.alignment: Qt.AlignRight | Qt.AlignVCenter
            Layout.maximumWidth: factRow.width * 0.55
            text: factRow.value
            typeRole: DesktopTheme.text.bodySm
            color: factRow.tone
            elide: Text.ElideRight
        }
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            width: parent.width
            spacing: 14
            topPadding: 4
            bottomPadding: 24

            DesktopText {
                width: parent.width
                visible: root.bulkNotice.length > 0
                text: root.bulkNotice
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.bulkError.length > 0
                text: root.bulkError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            GridLayout {
                width: parent.width
                columns: width >= 640 ? 2 : 1
                columnSpacing: 14
                rowSpacing: 14

                Rectangle {
                    id: coveragePanel
                    objectName: "lyricsCoveragePanel"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    implicitHeight: coverageColumn.implicitHeight + 28
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: coverageColumn
                        x: 14
                        y: 14
                        width: parent.width - 28
                        spacing: 10

                        DesktopText {
                            text: "Coverage"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.cardForeground
                        }

                        DesktopSkeleton {
                            visible: root.coverageLoading
                            width: parent.width
                            height: 48
                        }

                        DesktopErrorState {
                            id: coverageErrorState
                            objectName: "lyricsCoverageErrorState"
                            width: parent.width
                            height: implicitHeight
                            visible: !root.coverageLoading && root.coverageError.length > 0
                            title: "Failed to load coverage"
                            message: root.coverageError
                            retryText: "Retry"
                            onRetryRequested: root.loadCoverage()
                        }

                        Column {
                            width: parent.width
                            visible: !root.coverageLoading && root.coverageError.length === 0 && root.coverage === null
                            DesktopText {
                                text: "No coverage data available."
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 8
                            visible: !root.coverageLoading && root.coverageError.length === 0 && root.coverage !== null

                            DesktopText {
                                text: root.coverage ? root.coverage.percentageText : ""
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                            }

                            Rectangle {
                                width: parent.width
                                height: 8
                                radius: 4
                                color: DesktopTheme.color.muted

                                Rectangle {
                                    width: parent.width * Math.max(0, Math.min(100, root.coverage ? root.coverage.coveragePercentage : 0)) / 100
                                    height: parent.height
                                    radius: 4
                                    color: root.toneOf(root.coverage ? root.coverage.level : "")
                                }
                            }

                            Repeater {
                                model: root.coverage ? root.coverage.facts : []
                                delegate: FactRow { label: modelData.label; value: modelData.value; tone: root.toneOf(modelData.code) }
                            }

                            DesktopText {
                                visible: root.coverage !== null && root.coverage.sources.length > 0
                                text: "By source"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: root.coverage ? root.coverage.sources : []
                                delegate: FactRow { label: modelData.source; value: modelData.countText }
                            }
                        }
                    }
                }

                Rectangle {
                    id: syncPanel
                    objectName: "lyricsSyncPanel"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    implicitHeight: syncColumn.implicitHeight + 28
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: syncColumn
                        x: 14
                        y: 14
                        width: parent.width - 28
                        spacing: 10

                        DesktopText {
                            text: "Sync Status"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.cardForeground
                        }

                        DesktopSkeleton {
                            visible: root.syncLoading
                            width: parent.width
                            height: 48
                        }

                        DesktopErrorState {
                            id: syncErrorState
                            objectName: "lyricsSyncErrorState"
                            width: parent.width
                            height: implicitHeight
                            visible: !root.syncLoading && root.syncError.length > 0
                            title: "Failed to load sync status"
                            message: root.syncError
                            retryText: "Retry"
                            onRetryRequested: root.loadSyncStatus()
                        }

                        DesktopText {
                            visible: !root.syncLoading && root.syncError.length === 0 && root.syncStatus === null
                            text: "No sync data available."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Column {
                            width: parent.width
                            spacing: 8
                            visible: !root.syncLoading && root.syncError.length === 0 && root.syncStatus !== null

                            FactRow { label: "Last sync"; value: root.formatTimestamp(root.syncStatus ? root.syncStatus.lastSyncAt : null) }
                            Repeater {
                                model: root.syncStatus ? root.syncStatus.facts : []
                                delegate: FactRow { label: modelData.label; value: modelData.value; tone: root.toneOf(modelData.code) }
                            }

                            DesktopText {
                                text: "Latest run"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                visible: root.latestRun === null
                                text: "No recent run"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }

                            Column {
                                width: parent.width
                                spacing: 6
                                visible: root.latestRun !== null

                                Repeater {
                                    model: root.latestRun ? root.latestRun.facts : []
                                    delegate: FactRow { label: modelData.label; value: modelData.value }
                                }
                            }

                            Rectangle {
                                width: parent.width
                                height: 1
                                color: DesktopTheme.color.border
                            }

                            DesktopButton {
                                id: fetchButton
                                objectName: "lyricsBulkFetchButton"
                                visible: root.isSuperAdmin
                                text: root.bulkBusy ? "Fetching..." : "Fetch Missing Lyrics"
                                iconName: "refresh"
                                size: "sm"
                                variant: "outline"
                                enabled: !root.bulkBusy
                                onClicked: root.triggerBulkFetch()
                            }
                        }
                    }
                }
            }
        }
    }
}
