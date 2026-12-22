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

    readonly property alias summary: summaryRead.value
    readonly property alias engagement: engagementRead.value
    readonly property alias topTracks: tracksRead.rows
    readonly property alias topArtists: artistsRead.rows
    readonly property alias summaryLoading: summaryRead.loading
    readonly property alias engagementLoading: engagementRead.loading
    readonly property alias tracksLoading: tracksRead.loading
    readonly property alias artistsLoading: artistsRead.loading
    property string validationError: ""
    property string fromValue: ""
    property string toValue: ""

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

    OpsFormat { id: fmt }

    component ActivityRead: DesktopLiveRead {
        api: root.effectiveApi
        query: ({ from: root.fromValue, to: root.toValue })
        families: ["activity"]
        sampleInterval: 30000
    }

    ActivityRead { id: summaryRead; path: "/api/admin/activity/summary" }
    ActivityRead { id: engagementRead; path: "/api/admin/activity/engagement" }
    ActivityRead { id: tracksRead; path: "/api/admin/activity/top-tracks" }
    ActivityRead { id: artistsRead; path: "/api/admin/activity/top-artists" }

    Component.onCompleted: root.showPreset(30 * 24)

    function showPreset(hours) {
        fromField.text = fmt.daysAgoIso(hours / 24)
        toField.text = fmt.todayIso()
        root.loadAll()
        presets.hours = hours
    }

    function loadAll() {
        const from = fromField.text.trim()
        const to = toField.text.trim()
        presets.hours = 0
        if (from.length === 0 || to.length === 0) {
            root.validationError = "Both date fields are required."
            return
        }
        root.validationError = ""
        root.fromValue = from
        root.toValue = to
        for (const read of [summaryRead, engagementRead, tracksRead, artistsRead]) read.load()
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            OpsRangePresets {
                id: presets
                width: parent.width
                presets: [{ label: "7d", hours: 7 * 24 }, { label: "30d", hours: 30 * 24 }, { label: "90d", hours: 90 * 24 }]
                onPicked: hours => root.showPreset(hours)
            }

            Flow {
                width: parent.width
                spacing: 8
                DesktopTextField {
                    id: fromField
                    objectName: "activityFrom"
                    width: Math.min(150, parent.width)
                    label: "From (YYYY-MM-DD)"
                    onAccepted: root.loadAll()
                }
                DesktopTextField {
                    id: toField
                    objectName: "activityTo"
                    width: Math.min(150, parent.width)
                    label: "To (YYYY-MM-DD)"
                    onAccepted: root.loadAll()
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
                    value: root.summary ? fmt.count(root.summary.total_plays) : "—"
                }
                OpsStatCard {
                    objectName: "activityUniqueTracksCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Tracks"
                    value: root.summary ? fmt.count(root.summary.unique_tracks) : "—"
                }
                OpsStatCard {
                    objectName: "activityUniqueArtistsCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Artists"
                    value: root.summary ? fmt.count(root.summary.unique_artists) : "—"
                }
                OpsStatCard {
                    objectName: "activityListeningTimeCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Listening Time"
                    value: root.summary ? fmt.durationSeconds(root.summary.total_listening_time) : "—"
                }
            }

            OpsReadState { width: parent.width; read: summaryRead; subject: "activity summary" }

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
                    value: root.engagement ? fmt.count(root.engagement.active_users) : "—"
                }
                OpsStatCard {
                    objectName: "engagementPlaysPerUserCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Plays/User"
                    value: root.engagement ? Number(root.engagement.avg_plays_per_user || 0).toFixed(1) : "—"
                }
                OpsStatCard {
                    objectName: "engagementSessionCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Session"
                    value: root.engagement ? fmt.durationSeconds(Math.round(Number(root.engagement.avg_session_length || 0))) : "—"
                }
            }

            OpsReadState { width: parent.width; read: engagementRead; subject: "engagement" }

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
                        OpsReadState { width: parent.width; read: tracksRead; subject: "top tracks" }
                        DesktopTable {
                            visible: tracksRead.value !== null
                            width: parent.width
                            height: Math.max(120, Math.min(360, root.topTrackRows.length * 36 + 40))
                            columns: ["#", "Track", "Artist", "Plays"]
                            shares: [1, 5, 4, 1.5]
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
                        OpsReadState { width: parent.width; read: artistsRead; subject: "top artists" }
                        DesktopTable {
                            visible: artistsRead.value !== null
                            width: parent.width
                            height: Math.max(120, Math.min(360, root.topArtistRows.length * 36 + 40))
                            columns: ["#", "Artist", "Plays"]
                            shares: [1, 8, 2]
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
