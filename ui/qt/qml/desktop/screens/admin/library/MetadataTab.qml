import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Metadata tab: sync status, provider switches, album match reviews and video match reviews. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var syncStatus: null
    property bool syncLoading: false
    property string syncError: ""
    property var providers: []
    property bool providersLoading: false
    property string providersError: ""
    property string providerError: ""
    property int genresCount: 0
    property bool syncBusy: false
    property bool genreSyncBusy: false
    property string actionNotice: ""
    property string actionError: ""

    property var reviews: []
    property string reviewsCursor: ""
    property bool reviewsHasNext: false
    property bool reviewsLoading: false
    property string reviewsError: ""
    property string reviewsLoadMoreError: ""

    property alias triggerSyncButton: triggerSyncButton
    property alias triggerGenreSyncButton: triggerGenreSyncButton
    property alias providersRepeater: providersRepeater
    property alias matchReviewRepeater: matchReviewRepeater
    property alias loadMoreReviewsButton: loadMoreReviewsButton
    property alias musicBrainzMatchDialog: musicBrainzMatchDialog
    property alias videoMatchSection: videoMatchSection

    readonly property bool isSuperAdmin: {
        if (!root.auth) return false;
        if (root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    readonly property bool canManageProviders: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_ADMIN" || String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function reasonLabel(reason) {
        switch (String(reason)) {
        case "no_candidates": return "No candidates found";
        case "low_score": return "Best score too low";
        case "close_runner_up": return "Runner-up scores too close";
        case "track_count_differs": return "Track count differs";
        case "track_lengths_differ": return "Track lengths differ";
        default: return String(reason || "");
        }
    }

    function providerWaitDescription(id) {
        if (id === "musicbrainz") return "Automatic album matching waits while MusicBrainz is off.";
        if (id === "tvdb" || id === "tmdb" || id === "local") return "Refreshes for titles matched with this provider wait while it is off.";
        return "Metadata updates from this provider wait while it is off.";
    }

    function formatRelativeTime(iso) {
        if (!iso) return "Never";
        const date = new Date(iso);
        if (isNaN(date.getTime())) return String(iso);
        const diffMins = Math.floor((Date.now() - date.getTime()) / 60000);
        if (diffMins < 1) return "Just now";
        if (diffMins < 60) return diffMins + "m ago";
        const diffHours = Math.floor(diffMins / 60);
        if (diffHours < 24) return diffHours + "h ago";
        return date.toLocaleDateString();
    }

    function formatTimestamp(iso) {
        if (!iso) return "";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
    }

    function coverageText() {
        if (!root.syncStatus) return "0.0% coverage";
        const total = Number(root.syncStatus.totalTracks || 0);
        const synced = Number(root.syncStatus.syncedTracks || 0);
        if (total <= 0) return "0.0% coverage";
        return ((synced / total) * 100).toFixed(1) + "% coverage";
    }

    function loadSyncStatus() {
        if (!root.api) {
            root.syncError = "Administrator API is not available.";
            root.syncLoading = false;
            return;
        }
        root.syncLoading = true;
        root.syncError = "";
        root.api.get("/api/admin/metadata/sync-status", function(response) {
            root.syncLoading = false;
            if (!response || !response.ok) {
                root.syncError = root.apiError(response, "Failed to load metadata status.");
                return;
            }
            root.syncStatus = response.data && response.data.data ? response.data.data : null;
        });
    }

    function loadProviders() {
        if (!root.api) {
            root.providersError = "Administrator API is not available.";
            root.providersLoading = false;
            return;
        }
        root.providersLoading = true;
        root.providersError = "";
        root.providerError = "";
        root.api.get("/api/admin/metadata/providers", function(response) {
            root.providersLoading = false;
            if (!response || !response.ok) {
                root.providersError = root.apiError(response, "Unable to load metadata providers.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.providers = Array.isArray(data) ? data : [];
        });
    }

    function loadGenreCount() {
        if (!root.api) return;
        root.api.getWithQuery("/api/genres/", { flat: true }, function(response) {
            if (!response || !response.ok) return;
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.genresCount = Array.isArray(data) ? data.length : 0;
        });
    }

    function loadReviews(cursor, reset) {
        if (!root.api) {
            root.reviewsError = "Administrator API is not available.";
            root.reviewsLoading = false;
            return;
        }
        const query = { limit: 50 };
        if (cursor && cursor.length > 0) query.cursor = cursor;
        root.reviewsLoading = true;
        if (reset) {
            root.reviewsError = "";
        }
        root.reviewsLoadMoreError = "";
        root.api.getWithQuery("/api/admin/metadata/match/reviews", query, function(response) {
            root.reviewsLoading = false;
            if (!response || !response.ok) {
                if (reset) {
                    root.reviews = [];
                    root.reviewsError = root.apiError(response, "Unable to load the albums that need review.");
                } else {
                    root.reviewsLoadMoreError = "Unable to load more albums.";
                }
                return;
            }
            const page = response.data && response.data.data ? response.data.data : null;
            if (!page) {
                if (reset) root.reviewsError = "The match review list response has no data.";
                return;
            }
            const items = Array.isArray(page.items) ? page.items : [];
            root.reviews = reset ? items : root.reviews.concat(items);
            root.reviewsCursor = page.next_cursor !== null && page.next_cursor !== undefined ? String(page.next_cursor) : "";
            root.reviewsHasNext = page.has_next_page === true;
        });
    }

    function reloadReviews() {
        root.reviews = [];
        root.reviewsCursor = "";
        root.reviewsHasNext = false;
        root.reviewsLoadMoreError = "";
        root.loadReviews("", true);
    }

    function loadMoreReviews() {
        if (root.reviewsLoading || !root.reviewsHasNext || root.reviewsCursor.length === 0) return;
        root.loadReviews(root.reviewsCursor, false);
    }

    function triggerSync() {
        if (root.syncBusy || !root.isSuperAdmin) return;
        if (!root.api) {
            root.actionError = "Administrator API is not available.";
            return;
        }
        root.syncBusy = true;
        root.actionNotice = "";
        root.actionError = "";
        root.api.post("/api/admin/metadata/trigger-sync", {}, function(response) {
            root.syncBusy = false;
            if (!response || !response.ok) {
                root.actionError = root.apiError(response, "Failed to trigger metadata sync.");
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            root.actionNotice = "Dispatched " + Number(result.jobsDispatched || 0) + " metadata sync jobs.";
            root.loadSyncStatus();
        });
    }

    function triggerGenreSync() {
        if (root.genreSyncBusy || !root.isSuperAdmin) return;
        if (!root.api) {
            root.actionError = "Administrator API is not available.";
            return;
        }
        root.genreSyncBusy = true;
        root.actionNotice = "";
        root.actionError = "";
        root.api.post("/api/admin/metadata/trigger-sync", { source: "genres" }, function(response) {
            root.genreSyncBusy = false;
            if (!response || !response.ok) {
                root.actionError = root.apiError(response, "Failed to trigger genre sync.");
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            root.actionNotice = "Dispatched " + Number(result.jobsDispatched || 0) + " genre sync jobs.";
            root.loadSyncStatus();
        });
    }

    function toggleProvider(providerId, enabled) {
        if (!root.canManageProviders || !root.providers) return;
        if (!root.api) {
            root.providerError = "Administrator API is not available.";
            return;
        }
        root.providerError = "";
        root.api.patch("/api/admin/metadata/providers/" + encodeURIComponent(String(providerId)), {
            enabled: enabled === true
        }, function(response) {
            if (!response || !response.ok) {
                root.providerError = "Could not change provider. " + root.apiError(response, "Request failed.");
                root.providers = root.providers.slice();
                return;
            }
            const updated = response.data && response.data.data ? response.data.data : null;
            if (updated) {
                const next = [];
                for (let i = 0; i < root.providers.length; ++i) {
                    next.push(root.providers[i].id === updated.id ? updated : root.providers[i]);
                }
                root.providers = next;
            } else {
                root.loadProviders();
            }
        });
    }

    function openAlbumMatch(review) {
        if (!review) return;
        root.musicBrainzMatchDialog.api = root.api;
        root.musicBrainzMatchDialog.openWith("album", review.albumPublicId, review.title, null);
    }

    function reload() {
        loadSyncStatus();
        loadProviders();
        loadGenreCount();
        reloadReviews();
    }

    Component.onCompleted: reload()

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            width: parent.width
            spacing: 14
            topPadding: 4
            bottomPadding: 24

            Row {
                width: parent.width
                spacing: 8
                layoutDirection: Qt.RightToLeft

                DesktopButton {
                    id: triggerSyncButton
                    objectName: "metadataTriggerSyncButton"
                    visible: root.isSuperAdmin
                    text: root.syncBusy ? "Triggering..." : "Trigger Sync"
                    iconName: "refresh"
                    size: "sm"
                    variant: "secondary"
                    enabled: !root.syncBusy && !root.genreSyncBusy
                    onClicked: root.triggerSync()
                }

                DesktopButton {
                    id: triggerGenreSyncButton
                    objectName: "metadataTriggerGenreSyncButton"
                    visible: root.isSuperAdmin
                    text: root.genreSyncBusy ? "Syncing..." : "Sync Genres"
                    iconName: "genres"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.genreSyncBusy && !root.syncBusy
                    onClicked: root.triggerGenreSync()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.actionNotice.length > 0
                text: root.actionNotice
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.actionError.length > 0
                text: root.actionError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            // Sync summary
            Column {
                width: parent.width
                spacing: 10

                DesktopSkeleton {
                    visible: root.syncLoading
                    width: parent.width
                    height: 72
                }

                Rectangle {
                    visible: !root.syncLoading && root.syncError.length > 0
                    width: parent.width
                    height: syncErrorColumn.implicitHeight + 24
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: syncErrorColumn
                        x: 14
                        y: 12
                        width: parent.width - 28
                        spacing: 6
                        DesktopText {
                            width: parent.width
                            text: "Failed to load metadata status."
                            typeRole: DesktopTheme.text.body
                            color: DesktopTheme.color.destructive
                        }
                        DesktopText {
                            width: parent.width
                            text: root.syncError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopButton {
                            text: "Retry sync status"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadSyncStatus()
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.syncLoading && root.syncError.length === 0

                    GridLayout {
                        width: parent.width
                        columns: width >= 900 ? 6 : (width >= 560 ? 3 : 2)
                        columnSpacing: 10
                        rowSpacing: 10

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncTotalColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncTotalColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Total Tracks"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.syncStatus ? (root.syncStatus.totalTracks || 0) : 0); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }
                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncSyncedColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncSyncedColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Synced"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.syncStatus ? (root.syncStatus.syncedTracks || 0) : 0); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.success; elide: Text.ElideRight }
                                DesktopText {
                                    width: parent.width
                                    text: root.coverageText()
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncPendingColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncPendingColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Pending"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.syncStatus ? (root.syncStatus.pendingTracks || 0) : 0); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }
                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncFailedColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncFailedColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Failed"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.syncStatus ? (root.syncStatus.failedTracks || 0) : 0); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.destructive; elide: Text.ElideRight }
                            }
                        }
                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncLastColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncLastColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Last Sync"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: root.formatRelativeTime(root.syncStatus ? root.syncStatus.lastSyncAt : null); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }
                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 110
                            height: Math.max(78, syncGenresColumn.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1
                            Column {
                                id: syncGenresColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 4
                                DesktopText { width: parent.width; text: "Genres"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.genresCount); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }
                    }

                    Rectangle {
                        visible: root.syncStatus !== null && root.syncStatus.sources
                            && root.syncStatus.sources.length > 0
                        width: parent.width
                        height: sourcesColumn.implicitHeight + 70
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.card
                        border.color: DesktopTheme.color.border
                        border.width: 1

                        Column {
                            id: sourcesColumn
                            x: 14
                            y: 12
                            width: parent.width - 28
                            spacing: 6

                            DesktopText {
                                text: "Sync Jobs"
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.cardForeground
                            }

                            Repeater {
                                model: root.syncStatus && root.syncStatus.sources ? root.syncStatus.sources : []
                                delegate: RowLayout {
                                    width: sourcesColumn.width
                                    spacing: 16
                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.maximumWidth: 180
                                        Layout.minimumWidth: 60
                                        text: String(modelData.name || "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                    DesktopText {
                                        text: "Synced " + String(modelData.synced || 0)
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.success
                                    }
                                    DesktopText {
                                        visible: Number(modelData.failed || 0) > 0
                                        text: "Failed " + String(modelData.failed || 0)
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.warning
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Providers
            Rectangle {
                width: parent.width
                height: providersColumn.implicitHeight + 28
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                border.color: DesktopTheme.color.border
                border.width: 1

                Column {
                    id: providersColumn
                    x: 14
                    y: 14
                    width: parent.width - 28
                    spacing: 8

                    DesktopText {
                        text: "Providers"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.cardForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.providersLoading
                        text: "Loading metadata providers…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 4
                        visible: !root.providersLoading && root.providersError.length > 0
                        DesktopText {
                            width: parent.width
                            text: "Unable to load metadata providers."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopText {
                            width: parent.width
                            visible: root.providersError.length > 0
                            text: root.providersError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopButton {
                            text: "Retry providers"
                            size: "sm"
                            variant: "ghost"
                            enabled: !root.providersLoading
                            onClicked: root.loadProviders()
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.providerError.length > 0
                        text: root.providerError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Repeater {
                        id: providersRepeater
                        model: root.providers
                        delegate: Rectangle {
                            readonly property var provider: modelData
                            width: providersColumn.width
                            height: providerRow.implicitHeight + 16
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.background
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Row {
                                id: providerRow
                                x: 10
                                y: 8
                                width: parent.width - 20
                                spacing: 12

                                Column {
                                    width: parent.width - providerState.width - 12
                                    spacing: 2

                                    DesktopText {
                                        width: parent.width
                                        text: String(provider.name || provider.id || "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: root.providerWaitDescription(provider.id)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                }

                                Row {
                                    id: providerState
                                    spacing: 10

                                    DesktopText {
                                        text: provider.configured ? "Configured" : "Not configured"
                                        typeRole: DesktopTheme.text.caption
                                        color: provider.configured ? DesktopTheme.color.success : DesktopTheme.color.mutedForeground
                                    }

                                    DesktopText {
                                        text: provider.enabled ? "On" : "Off"
                                        typeRole: DesktopTheme.text.caption
                                        color: provider.enabled ? DesktopTheme.color.success : DesktopTheme.color.mutedForeground
                                    }

                                    DesktopSwitch {
                                        objectName: "metadataProviderSwitch-" + String(provider.id || "")
                                        visible: root.canManageProviders
                                        checked: provider.enabled === true
                                        enabled: root.canManageProviders
                                        onToggled: function(checked) { root.toggleProvider(provider.id, checked) }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Reviews and video matching
            GridLayout {
                width: parent.width
                columns: width >= 700 ? 2 : 1
                columnSpacing: 14
                rowSpacing: 14

                Rectangle {
                    Layout.fillWidth: true
                    Layout.preferredHeight: albumReviewColumn.implicitHeight + 28
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: albumReviewColumn
                        x: 14
                        y: 14
                        width: parent.width - 28
                        spacing: 8

                        DesktopText {
                            text: "Album reviews"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.cardForeground
                        }

                        DesktopText {
                            width: parent.width
                            text: "Albums automatic matching could not match confidently, most recently checked first."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopSkeleton {
                            visible: root.reviewsLoading && root.reviews.length === 0
                            width: parent.width
                            height: 64
                        }

                        RowLayout {
                            width: parent.width
                            spacing: 8
                            visible: !root.reviewsLoading && root.reviewsError.length > 0
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: root.reviewsError
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.destructive
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                            DesktopButton {
                                Layout.alignment: Qt.AlignTop
                                text: "Retry"
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.reviewsLoading
                                onClicked: root.reloadReviews()
                            }
                        }

                        DesktopText {
                            visible: !root.reviewsLoading && root.reviewsError.length === 0 && root.reviews.length === 0
                            text: "No albums need a match review."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            id: matchReviewRepeater
                            model: root.reviews
                            delegate: Rectangle {
                                readonly property var review: modelData
                                width: albumReviewColumn.width
                                height: reviewRow.implicitHeight + 16
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.background
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Row {
                                    id: reviewRow
                                    x: 10
                                    y: 8
                                    width: parent.width - 20
                                    spacing: 8

                                    Column {
                                        width: parent.width - matchButton.width - 8
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: String(review.title || "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: root.reasonLabel(review.reason) + " · Score "
                                                + (review.bestScore !== null && review.bestScore !== undefined ? String(review.bestScore) : "—")
                                                + " · " + root.formatTimestamp(review.checkedAt)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            wrapMode: Text.WordWrap
                                            elide: Text.ElideNone
                                        }
                                    }

                                    DesktopButton {
                                        id: matchButton
                                        objectName: "matchAlbumButton-" + String(review.albumPublicId || "")
                                        text: "Match"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openAlbumMatch(review)
                                    }
                                }
                            }
                        }

                        DesktopText {
                            visible: root.reviewsLoadMoreError.length > 0
                            text: root.reviewsLoadMoreError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.destructive
                        }

                        DesktopButton {
                            id: loadMoreReviewsButton
                            objectName: "matchReviewsLoadMoreButton"
                            visible: root.reviewsHasNext
                            text: root.reviewsLoading ? "Loading..." : "Load more"
                            size: "sm"
                            variant: "outline"
                            enabled: !root.reviewsLoading
                            onClicked: root.loadMoreReviews()
                        }
                    }
                }

                VideoMatchReviewSection {
                    id: videoMatchSection
                    objectName: "videoMatchReviewSection"
                    Layout.fillWidth: true
                    Layout.preferredHeight: Math.max(420, albumReviewColumn.implicitHeight + 28)
                    api: root.api
                    auth: root.auth
                }
            }
        }
    }

    MusicBrainzMatchDialog {
        id: musicBrainzMatchDialog
        api: root.api
        onApplied: function(result) {
            root.reloadReviews();
            if (result && result.fields) {
                const count = Array.isArray(result.fields) ? result.fields.length : 0;
                root.actionNotice = "Matched with MusicBrainz" + (count > 0 ? ": " + result.fields.join(", ") : ".");
            } else {
                root.actionNotice = "Matched with MusicBrainz.";
            }
        }
    }
}
