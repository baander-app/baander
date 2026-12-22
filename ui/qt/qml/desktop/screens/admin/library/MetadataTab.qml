import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../ops"

/** Metadata tab: sync status, provider switches, album match reviews and video match reviews. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    readonly property var syncStatus: syncRead.value
    readonly property bool syncLoading: syncRead.loading
    readonly property string syncError: syncRead.errorMessage
    readonly property int genresCount: genresRead.rows.length
    readonly property var providers: providersRead.rows
    readonly property bool providersLoading: providersRead.loading
    readonly property string providersError: providersRead.errorMessage
    property string providerError: ""
    property bool providerBusy: false
    property bool syncBusy: false
    property bool genreSyncBusy: false
    property string actionNotice: ""
    property string actionError: ""

    readonly property var reviews: reviewsRead.rows
    readonly property string reviewsCursor: reviewsRead.cursor
    readonly property bool reviewsHasNext: reviewsRead.hasMore
    readonly property bool reviewsLoading: reviewsRead.loading
    readonly property string reviewsError: reviewsRead.errorMessage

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

    DesktopLiveRead {
        id: syncRead
        api: root.api
        path: "/api/admin/metadata/sync-status"
        families: ["admin-metadata"]
        sampleInterval: 30000
        failure: "Failed to load metadata status."
    }
    DesktopLiveRead {
        id: providersRead
        api: root.api
        path: "/api/admin/metadata/providers"
        families: ["admin-metadata"]
        held: root.providerBusy
        failure: "Unable to load metadata providers."
    }
    DesktopLiveRead {
        id: genresRead
        api: root.api
        path: "/api/genres/"
        query: ({ flat: true })
        families: ["admin-metadata"]
    }
    OpsCursorRead {
        id: reviewsRead
        api: root.api
        path: "/api/admin/metadata/match/reviews"
        families: ["admin-metadata"]
        held: musicBrainzMatchDialog.applying
        failure: "Unable to load the albums that need review."
    }
    DesktopRowModel { id: providerRows; items: root.providers; keyField: "id" }
    DesktopRowModel { id: reviewRows; items: root.reviews; keyField: "albumPublicId" }

    function loadSyncStatus() { syncRead.load(); }
    function loadProviders() { providersRead.load(); }
    function reloadReviews() { reviewsRead.load(); }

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
            syncRead.refresh();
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
            syncRead.refresh();
        });
    }

    function toggleProvider(providerId, enabled) {
        if (!root.canManageProviders || !root.providers) return;
        if (!root.api) {
            root.providerError = "Administrator API is not available.";
            return;
        }
        root.providerError = "";
        root.providerBusy = true;
        root.api.patch("/api/admin/metadata/providers/" + encodeURIComponent(String(providerId)), {
            enabled: enabled === true
        }, function(response) {
            root.providerBusy = false;
            const name = (root.providers.find(provider => provider.id === providerId) || { name: "the provider" }).name;
            if (!response || !response.ok) {
                root.providerError = "Could not change " + name + ". " + root.apiError(response, "Request failed.");
                return;
            }
            const updated = response.data && response.data.data ? response.data.data : null;
            if (updated === null) providersRead.refresh();
            else providersRead.show(root.providers.map(provider => provider.id === updated.id ? updated : provider), providersRead.meta);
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
        genresRead.load();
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

                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Total Tracks"
                            value: String(root.syncStatus ? root.syncStatus.totalTracks || 0 : 0)
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Synced"
                            value: String(root.syncStatus ? root.syncStatus.syncedTracks || 0 : 0)
                            accent: "success"
                            sub: root.coverageText()
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Pending"
                            value: String(root.syncStatus ? root.syncStatus.pendingTracks || 0 : 0)
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Failed"
                            value: String(root.syncStatus ? root.syncStatus.failedTracks || 0 : 0)
                            accent: "danger"
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Last Sync"
                            value: root.formatRelativeTime(root.syncStatus ? root.syncStatus.lastSyncAt : null)
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            Layout.fillHeight: true
                            Layout.minimumWidth: 110
                            label: "Genres"
                            value: String(root.genresCount)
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
                        model: providerRows
                        delegate: Rectangle {
                            readonly property var provider: JSON.parse(model.json)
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
                                        enabled: !root.providerBusy
                                        onToggled: function(on) {
                                            // The switch has set `checked` itself; it follows the server's answer again.
                                            checked = Qt.binding(() => provider.enabled === true);
                                            root.toggleProvider(provider.id, on);
                                        }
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
                    Layout.alignment: Qt.AlignTop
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
                            model: reviewRows
                            delegate: Rectangle {
                                readonly property var review: JSON.parse(model.json)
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
                            visible: reviewsRead.moreError.length > 0
                            text: "Unable to load more albums."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.destructive
                        }

                        DesktopButton {
                            id: loadMoreReviewsButton
                            objectName: "matchReviewsLoadMoreButton"
                            visible: root.reviewsHasNext
                            text: reviewsRead.loadingMore ? "Loading..." : "Load more"
                            size: "sm"
                            variant: "outline"
                            enabled: !reviewsRead.loadingMore
                            onClicked: reviewsRead.loadMore()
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
        onApplied: reviewsRead.refresh()
    }
}
