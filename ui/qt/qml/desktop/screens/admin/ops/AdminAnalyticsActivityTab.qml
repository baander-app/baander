import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Activity analytics tab: date range, summary, engagement and top tracks/artists. */
FocusScope {
    id: root
    objectName: "adminAnalyticsActivityTab"

    property var api: null
    property var router: null
    property var controller: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var summary: null
    property var engagement: null
    property var topTracks: []
    property var topArtists: []
    property bool summaryLoading: false
    property bool engagementLoading: false
    property bool tracksLoading: false
    property bool artistsLoading: false
    property string summaryError: ""
    property string engagementError: ""
    property string tracksError: ""
    property string artistsError: ""
    property string validationError: ""

    readonly property var topTrackRows: {
        const rows = []
        for (let i = 0; i < root.topTracks.length; ++i) {
            const t = root.topTracks[i] || ({})
            rows.push([String(i + 1), String(t.track_name || "—"), t.artist_name ? String(t.artist_name) : "—", String(t.play_count != null ? t.play_count : 0)])
        }
        return rows
    }
    readonly property var topArtistRows: {
        const rows = []
        for (let i = 0; i < root.topArtists.length; ++i) {
            const a = root.topArtists[i] || ({})
            rows.push([String(i + 1), String(a.artist_name || "—"), String(a.play_count != null ? a.play_count : 0)])
        }
        return rows
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: {
        fromField.text = fmt.daysAgoIso(30)
        toField.text = fmt.todayIso()
        root.loadAll()
    }

    function loadSummary() {
        root.summaryLoading = true
        root.summaryError = ""
        net.get("/api/admin/activity/summary", { from: root.fromValue, to: root.toValue }, function(response) {
            root.summaryLoading = false
            if (!response || !response.ok) {
                root.summaryError = fmt.apiError(response)
                return
            }
            root.summary = fmt.payload(response)
        })
    }

    function loadEngagement() {
        root.engagementLoading = true
        root.engagementError = ""
        net.get("/api/admin/activity/engagement", { from: root.fromValue, to: root.toValue }, function(response) {
            root.engagementLoading = false
            if (!response || !response.ok) {
                root.engagementError = fmt.apiError(response)
                return
            }
            root.engagement = fmt.payload(response)
        })
    }

    function loadTracks() {
        root.tracksLoading = true
        root.tracksError = ""
        net.get("/api/admin/activity/top-tracks", { from: root.fromValue, to: root.toValue }, function(response) {
            root.tracksLoading = false
            if (!response || !response.ok) {
                root.tracksError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.topTracks = Array.isArray(data) ? data : []
        })
    }

    function loadArtists() {
        root.artistsLoading = true
        root.artistsError = ""
        net.get("/api/admin/activity/top-artists", { from: root.fromValue, to: root.toValue }, function(response) {
            root.artistsLoading = false
            if (!response || !response.ok) {
                root.artistsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.topArtists = Array.isArray(data) ? data : []
        })
    }

    property string fromValue: ""
    property string toValue: ""

    function loadAll() {
        const from = fromField.text.trim()
        const to = toField.text.trim()
        if (from.length === 0 || to.length === 0) {
            root.validationError = "Both date fields are required."
            return
        }
        root.validationError = ""
        root.fromValue = from
        root.toValue = to
        loadSummary()
        loadEngagement()
        loadTracks()
        loadArtists()
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Flow {
                width: parent.width
                spacing: 8
                DesktopTextField {
                    id: fromField
                    objectName: "activityFrom"
                    width: Math.min(150, parent.width)
                    label: "From (YYYY-MM-DD)"
                }
                DesktopTextField {
                    id: toField
                    objectName: "activityTo"
                    width: Math.min(150, parent.width)
                    label: "To (YYYY-MM-DD)"
                }
                DesktopButton {
                    objectName: "activityApply"
                    text: "Apply"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.loadAll()
                }
            }

            OpsNotice {
                objectName: "activityValidationError"
                width: parent.width
                text: root.validationError
                kind: "error"
            }

            GridLayout {
                width: parent.width
                columns: width >= 640 ? 4 : (width >= 360 ? 2 : 1)
                columnSpacing: 12
                rowSpacing: 12

                OpsStatCard {
                    objectName: "activityPlaysCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Total Plays"
                    value: root.summaryLoading ? "…" : (root.summary ? fmt.count(root.summary.total_plays) : "—")
                }
                OpsStatCard {
                    objectName: "activityUniqueTracksCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Tracks"
                    value: root.summaryLoading ? "…" : (root.summary ? fmt.count(root.summary.unique_tracks) : "—")
                }
                OpsStatCard {
                    objectName: "activityUniqueArtistsCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Artists"
                    value: root.summaryLoading ? "…" : (root.summary ? fmt.count(root.summary.unique_artists) : "—")
                }
                OpsStatCard {
                    objectName: "activityListeningTimeCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Listening Time"
                    value: root.summaryLoading ? "…" : (root.summary ? fmt.durationSeconds(root.summary.total_listening_time) : "—")
                }
            }

            OpsNotice {
                width: parent.width
                visible: root.summaryError.length > 0
                text: root.summaryError.length > 0 ? "Failed to load activity summary: " + root.summaryError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadSummary()
            }

            GridLayout {
                width: parent.width
                columns: width >= 560 ? 3 : 2
                columnSpacing: 12
                rowSpacing: 12

                OpsStatCard {
                    objectName: "engagementUsersCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Active Users"
                    value: root.engagementLoading ? "…" : (root.engagement ? fmt.count(root.engagement.active_users) : "—")
                }
                OpsStatCard {
                    objectName: "engagementPlaysPerUserCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Plays/User"
                    value: root.engagementLoading ? "…" : (root.engagement ? Number(root.engagement.avg_plays_per_user || 0).toFixed(1) : "—")
                }
                OpsStatCard {
                    objectName: "engagementSessionCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Session"
                    value: root.engagementLoading ? "…" : (root.engagement ? fmt.durationSeconds(Math.round(Number(root.engagement.avg_session_length || 0))) : "—")
                }
            }

            OpsNotice {
                width: parent.width
                visible: root.engagementError.length > 0
                text: root.engagementError.length > 0 ? "Failed to load engagement: " + root.engagementError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadEngagement()
            }

            GridLayout {
                width: parent.width
                columns: width >= 640 ? 2 : 1
                columnSpacing: 12
                rowSpacing: 12

                DesktopCard {
                    objectName: "activityTopTracksCard"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    title: "Top Tracks"

                    Column {
                        width: parent.width
                        spacing: 6
                        Row {
                            visible: root.tracksLoading
                            spacing: 8
                            DesktopSpinner { width: 14; height: 14 }
                            DesktopText { text: "Loading top tracks..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.tracksError.length > 0
                            text: root.tracksError.length > 0 ? "Failed to load top tracks: " + root.tracksError : ""
                            kind: "error"
                            actionText: "Retry"
                            onActionActivated: root.loadTracks()
                        }
                        DesktopTable {
                            visible: !root.tracksLoading && root.tracksError.length === 0
                            width: parent.width
                            height: Math.max(120, Math.min(360, root.topTrackRows.length * 36 + 40))
                            columns: ["#", "Track", "Artist", "Plays"]
                            rows: root.topTrackRows
                            emptyText: "No play data in this period."
                        }
                    }
                }

                DesktopCard {
                    objectName: "activityTopArtistsCard"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    title: "Top Artists"

                    Column {
                        width: parent.width
                        spacing: 6
                        Row {
                            visible: root.artistsLoading
                            spacing: 8
                            DesktopSpinner { width: 14; height: 14 }
                            DesktopText { text: "Loading top artists..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.artistsError.length > 0
                            text: root.artistsError.length > 0 ? "Failed to load top artists: " + root.artistsError : ""
                            kind: "error"
                            actionText: "Retry"
                            onActionActivated: root.loadArtists()
                        }
                        DesktopTable {
                            visible: !root.artistsLoading && root.artistsError.length === 0
                            width: parent.width
                            height: Math.max(120, Math.min(360, root.topArtistRows.length * 36 + 40))
                            columns: ["#", "Artist", "Plays"]
                            rows: root.topArtistRows
                            emptyText: "No play data in this period."
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }
}
