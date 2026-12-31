import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../ops"

/** Metadata tab: sync status, provider switches, and the albums, videos, audiobooks, podcasts, magazines, comics and books that need a review. */
FocusScope {
    id: root
    /** For the dialogs and the section that match albums and videos. */
    property var client: null
    property var auth: null

    readonly property var syncStatus: syncRead.value
    readonly property bool syncLoading: syncRead.loading
    readonly property string syncError: syncRead.errorMessage
    readonly property int genresCount: genresRead.rows.length
    /** The provider that was switched here, as the server answered, until the providers are read again. */
    property var savedProvider: null
    readonly property var providers: providersRead.rows.map(provider => root.savedProvider !== null && provider.id === root.savedProvider.id ? root.savedProvider : provider)
    readonly property bool providersLoading: providersRead.loading
    readonly property string providersError: providersRead.errorMessage
    property string providerError: ""
    property bool providerBusy: false
    property bool syncBusy: false
    property bool genreSyncBusy: false
    property string actionNotice: ""
    property string actionError: ""

    readonly property var reviews: reviewsRead.rows
    readonly property bool reviewsHasNext: !reviewsRead.complete
    readonly property bool reviewsLoading: reviewsRead.loading
    readonly property string reviewsError: reviewsRead.errorMessage

    property alias triggerSyncButton: triggerSyncButton
    property alias triggerGenreSyncButton: triggerGenreSyncButton
    property alias providersRepeater: providersRepeater
    property alias matchReviewRepeater: matchReviewRepeater
    property alias loadMoreReviewsButton: loadMoreReviewsButton
    property alias musicBrainzMatchDialog: musicBrainzMatchDialog
    property alias videoMatchSection: videoMatchSection
    property alias audiobookReviewSection: audiobookReviewSection
    property alias podcastReviewSection: podcastReviewSection
    property alias readingReviewSection: readingReviewSection
    property alias bookReviewSection: bookReviewSection

    readonly property bool isSuperAdmin: root.auth !== null && root.auth.isSuperAdmin === true

    readonly property bool canManageProviders: root.auth !== null && root.auth.isAdmin === true

    function formatRelativeTime(iso) {
        return iso ? DesktopRelativeTime.format(iso) : "Never";
    }

    function formatTimestamp(iso) {
        if (!iso) return "";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
    }

    ClientRead {
        id: syncRead
        client: root.client
        name: "admin.metadataSync"
    }
    ClientRead {
        id: providersRead
        client: root.client
        name: "admin.metadataProviders"
        held: root.providerBusy
        onChanged: root.savedProvider = null
    }
    ClientRead {
        id: genresRead
        client: root.client
        name: "admin.genres"
    }
    ClientRead {
        id: reviewsRead
        client: root.client
        name: "admin.albumReviews"
        held: musicBrainzMatchDialog.applying
    }
    ClientActions { id: actions; client: root.client }
    DesktopRowModel { id: providerRows; items: root.providers; keyField: "id" }
    DesktopRowModel { id: reviewRows; items: root.reviews; keyField: "albumPublicId" }

    function loadSyncStatus() { syncRead.retry(); }
    function loadProviders() { providersRead.retry(); }
    function reloadReviews() { reviewsRead.retry(); }

    function startSync(parameters, busy) {
        if (root[busy] || !root.isSuperAdmin) return;
        root[busy] = true;
        root.actionNotice = "";
        root.actionError = "";
        actions.call("metadata.sync", parameters, function(answer) {
            root[busy] = false;
            if (!answer.ok) {
                root.actionError = answer.error;
                return;
            }
            root.actionNotice = answer.value.message;
            syncRead.refresh();
        });
    }

    function triggerSync() { root.startSync({}, "syncBusy"); }
    function triggerGenreSync() { root.startSync({ source: "genres" }, "genreSyncBusy"); }

    function toggleProvider(providerId, enabled) {
        if (!root.canManageProviders) return;
        const provider = root.providers.find(entry => entry.id === providerId);
        root.providerError = "";
        root.providerBusy = true;
        actions.call("metadata.setProvider", { provider: providerId, name: provider ? provider.name : null, enabled: enabled }, function(answer) {
            root.providerBusy = false;
            if (answer.ok) root.savedProvider = answer.value;
            else root.providerError = answer.error;
        });
    }

    function openAlbumMatch(review) {
        if (!review) return;
        root.musicBrainzMatchDialog.openWith("album", review.albumPublicId, review.title, null);
    }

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

            DesktopErrorText {
                width: parent.width
                text: root.actionError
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
                        DesktopErrorText {
                            width: parent.width
                            text: "Failed to load metadata status."
                            typeRole: DesktopTheme.text.body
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
                            sub: root.syncStatus ? root.syncStatus.coverageText : "0.0% coverage"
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
                                heading: true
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
                        heading: true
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
                        DesktopErrorText {
                            width: parent.width
                            text: "Unable to load metadata providers."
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

                    DesktopErrorText {
                        width: parent.width
                        text: root.providerError
                    }

                    Column {
                        width: parent.width
                        spacing: 8

                        ArrowGroup {}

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
                                            text: provider.waitText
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
                                            accessibleName: String(provider.name || provider.id || "")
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
                            heading: true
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
                            DesktopErrorText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: root.reviewsError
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

                        Column {
                            width: parent.width
                            spacing: 8

                            ArrowGroup {}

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
                                                text: review.detailText + " · " + root.formatTimestamp(review.checkedAt)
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
                                            Accessible.name: text + ": " + String(review.title || "")
                                            size: "sm"
                                            variant: "outline"
                                            onClicked: root.openAlbumMatch(review)
                                        }
                                    }
                                }
                            }
                        }

                        DesktopErrorText {
                            visible: reviewsRead.moreError.length > 0
                            text: "Unable to load more albums."
                            typeRole: DesktopTheme.text.caption
                        }

                        DesktopButton {
                            id: loadMoreReviewsButton
                            objectName: "matchReviewsLoadMoreButton"
                            visible: root.reviewsHasNext
                            text: reviewsRead.loadingMore ? "Loading..." : "Load more"
                            size: "sm"
                            variant: "outline"
                            enabled: !reviewsRead.loadingMore
                            onClicked: reviewsRead.more()
                        }
                    }
                }

                VideoMatchReviewSection {
                    id: videoMatchSection
                    objectName: "videoMatchReviewSection"
                    Layout.fillWidth: true
                    Layout.preferredHeight: Math.max(420, albumReviewColumn.implicitHeight + 28)
                    client: root.client
                }

                AudiobookReviewSection {
                    id: audiobookReviewSection
                    objectName: "audiobookReviewSection"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    client: root.client
                }

                PodcastReviewSection {
                    id: podcastReviewSection
                    objectName: "podcastReviewSection"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    client: root.client
                }

                ReadingReviewSection {
                    id: readingReviewSection
                    objectName: "readingReviewSection"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    client: root.client
                }

                BookReviewSection {
                    id: bookReviewSection
                    objectName: "bookReviewSection"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    client: root.client
                }
            }
        }
    }

    MusicBrainzMatchDialog {
        id: musicBrainzMatchDialog
        client: root.client
        onApplied: reviewsRead.refresh()
    }
}
