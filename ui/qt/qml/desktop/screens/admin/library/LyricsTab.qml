import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Lyrics tab: coverage, sync status and the super-admin bulk fetch action. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var coverage: null
    property bool coverageLoading: false
    property string coverageError: ""
    property var syncStatus: null
    property bool syncLoading: false
    property string syncError: ""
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

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function formatPercentage(value) {
        const number = Number(value || 0);
        return isFinite(number) ? number.toFixed(1) + "%" : "0.0%";
    }

    function formatCount(value) {
        const number = Number(value || 0);
        if (!isFinite(number)) return String(value);
        const text = String(Math.trunc(number));
        return text.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
    }

    function coverageValue(key) {
        if (!root.coverage || root.coverage[key] === undefined || root.coverage[key] === null) return 0;
        return root.coverage[key];
    }

    function syncValue(key) {
        if (!root.syncStatus || root.syncStatus[key] === undefined || root.syncStatus[key] === null) return 0;
        return root.syncStatus[key];
    }

    function hasLatestRun() {
        return root.syncStatus !== null && root.syncStatus !== undefined
            && root.syncStatus.latestRun !== null && root.syncStatus.latestRun !== undefined;
    }

    function latestRunValue(key) {
        if (!root.hasLatestRun()) return 0;
        const value = root.syncStatus.latestRun[key];
        return value === undefined || value === null ? 0 : value;
    }

    function sourceEntries() {
        if (!root.coverage || !root.coverage.bySource) return [];
        const source = root.coverage.bySource;
        const entries = [];
        if (Array.isArray(source)) return entries;
        const keys = Object.keys(source);
        for (let i = 0; i < keys.length; ++i) {
            const count = Number(source[keys[i]]);
            entries.push({ source: keys[i], count: isFinite(count) ? count : 0 });
        }
        return entries;
    }

    function formatTimestamp(iso) {
        if (!iso) return "Never";
        const date = new Date(iso);
        if (isNaN(date.getTime())) return String(iso);
        return date.toLocaleString();
    }

    function loadCoverage() {
        if (!root.api) {
            root.coverageError = "Administrator API is not available.";
            root.coverageLoading = false;
            return;
        }
        root.coverageLoading = true;
        root.coverageError = "";
        root.api.get("/api/admin/lyrics/coverage", function(response) {
            root.coverageLoading = false;
            if (!response || !response.ok) {
                root.coverageError = root.apiError(response, "Failed to load lyrics coverage.");
                return;
            }
            root.coverage = response.data && response.data.data ? response.data.data : null;
        });
    }

    function loadSyncStatus() {
        if (!root.api) {
            root.syncError = "Administrator API is not available.";
            root.syncLoading = false;
            return;
        }
        root.syncLoading = true;
        root.syncError = "";
        root.api.get("/api/admin/lyrics/sync-status", function(response) {
            root.syncLoading = false;
            if (!response || !response.ok) {
                root.syncError = root.apiError(response, "Failed to load lyrics sync status.");
                return;
            }
            root.syncStatus = response.data && response.data.data ? response.data.data : null;
        });
    }

    function reload() {
        root.loadCoverage();
        root.loadSyncStatus();
    }

    function triggerBulkFetch() {
        if (root.bulkBusy || !root.isSuperAdmin) return;
        if (!root.api) {
            root.bulkError = "Administrator API is not available.";
            return;
        }
        root.bulkBusy = true;
        root.bulkNotice = "";
        root.bulkError = "";
        root.api.post("/api/admin/lyrics/bulk-fetch", {}, function(response) {
            root.bulkBusy = false;
            if (!response || !response.ok) {
                root.bulkError = root.apiError(response, "Failed to enqueue jobs.");
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            root.bulkNotice = "Enqueued " + Number(result.jobsEnqueued || 0) + " fetch jobs. Skipped "
                + Number(result.skippedNoArtist || 0) + " without an artist and "
                + Number(result.skippedNoLength || 0) + " without a length.";
            root.loadSyncStatus();
        });
    }

    Component.onCompleted: reload()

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

            Row {
                width: parent.width
                spacing: 14

                Rectangle {
                    id: coveragePanel
                    objectName: "lyricsCoveragePanel"
                    width: (parent.width - 14) / 2
                    height: coverageColumn.implicitHeight + 28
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
                            height: 150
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
                                text: root.formatPercentage(root.coverageValue("coveragePercentage"))
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                            }

                            Rectangle {
                                width: parent.width
                                height: 8
                                radius: 4
                                color: DesktopTheme.color.muted

                                Rectangle {
                                    width: parent.width * Math.max(0, Math.min(100, Number(root.coverageValue("coveragePercentage") || 0))) / 100
                                    height: parent.height
                                    radius: 4
                                    color: Number(root.coverageValue("coveragePercentage") || 0) >= 80 ? DesktopTheme.color.success
                                        : (Number(root.coverageValue("coveragePercentage") || 0) >= 50 ? DesktopTheme.color.warning : DesktopTheme.color.destructive)
                                }
                            }

                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Total tracks"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: root.formatCount(root.coverageValue("totalTracks")); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                            }
                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "With lyrics"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: root.formatCount(root.coverageValue("tracksWithLyrics")); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.success }
                            }
                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Without lyrics"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: root.formatCount(root.coverageValue("tracksWithoutLyrics")); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.destructive }
                            }

                            DesktopText {
                                visible: root.sourceEntries().length > 0
                                text: "By source"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: root.sourceEntries()
                                delegate: Row {
                                    width: coverageColumn.width
                                    DesktopText {
                                        width: parent.width - 100
                                        text: String(modelData.source)
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    DesktopText {
                                        text: root.formatCount(modelData.count)
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                    }
                                }
                            }
                        }
                    }
                }

                Rectangle {
                    id: syncPanel
                    objectName: "lyricsSyncPanel"
                    width: (parent.width - 14) / 2
                    height: syncColumn.implicitHeight + 28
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
                            height: 150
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

                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Last sync"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: root.formatTimestamp((root.syncStatus ? root.syncStatus.lastSyncAt : null)); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                            }
                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Jobs in the past 7 days"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: String(root.syncValue("recentJobs") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                            }
                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Completed jobs"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: String(root.syncValue("completedJobs") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.success }
                            }
                            Row { width: parent.width
                                DesktopText { width: parent.width - 100; text: "Failed jobs"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                DesktopText { text: String(root.syncValue("failedJobs") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.destructive }
                            }

                            DesktopText {
                                text: "Latest run"
                                typeRole: DesktopTheme.text.label
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                visible: !root.hasLatestRun()
                                text: "No recent run"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }

                            Column {
                                width: parent.width
                                spacing: 6
                                visible: root.hasLatestRun()

                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Queued"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("queued") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Found"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("found") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "No match"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("noMatch") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Skipped for a missing artist"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("skippedNoArtist") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Skipped for a missing length"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("skippedNoLength") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Rejected"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("rejected") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
                                }
                                Row { width: parent.width
                                    DesktopText { width: parent.width - 130; text: "Unavailable"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                                    DesktopText { text: String(root.latestRunValue("unavailable") || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.foreground }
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
                                enabled: !root.bulkBusy && root.api !== null
                                onClicked: root.triggerBulkFetch()
                            }
                        }
                    }
                }
            }
        }
    }
}
