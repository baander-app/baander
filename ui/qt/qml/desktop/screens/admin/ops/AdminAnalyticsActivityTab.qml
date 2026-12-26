import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Activity analytics tab: date range, summary, engagement and top tracks/artists. */
FocusScope {
    id: root
    objectName: "adminAnalyticsActivityTab"

    property var client: null
    property var router: null
    property var controller: null

    readonly property alias summary: summaryRead.value
    readonly property alias engagement: engagementRead.value
    readonly property alias topTracks: tracksRead.rows
    readonly property alias topArtists: artistsRead.rows
    readonly property alias summaryLoading: summaryRead.loading
    readonly property alias engagementLoading: engagementRead.loading
    readonly property alias tracksLoading: tracksRead.loading
    readonly property alias artistsLoading: artistsRead.loading
    property string validationError: ""
    /** The days that are shown, or null before the first. */
    property var range: null

    readonly property var topTrackRows: root.topTracks.map((track, index) => [
        String(index + 1), String(track.track_name || "—"), String(track.artist_name || "—"), String(track.play_count || 0)
    ])
    readonly property var topArtistRows: root.topArtists.map((artist, index) => [
        String(index + 1), String(artist.artist_name || "—"), String(artist.play_count || 0)
    ])

    anchors.fill: parent
    focus: false

    OpsFormat { id: fmt }

    component ActivityRead: ClientRead {
        client: root.client
        active: root.range !== null
        parameters: root.range || ({})
    }

    ActivityRead { id: summaryRead; name: "adminActivity.summary" }
    ActivityRead { id: engagementRead; name: "adminActivity.engagement" }
    ActivityRead { id: tracksRead; name: "adminActivity.topTracks" }
    ActivityRead { id: artistsRead; name: "adminActivity.topArtists" }
    ClientActions { id: actions; client: root.client }

    Component.onCompleted: root.showPreset(30 * 24)

    function showPreset(hours) {
        fromField.text = fmt.daysAgoIso(hours / 24)
        toField.text = fmt.todayIso()
        root.loadAll()
        presets.hours = hours
    }

    function loadAll() {
        presets.hours = 0
        actions.call("adminActivity.range", { from: fromField.text, to: toField.text }, function(answer) {
            root.validationError = answer.error
            if (!answer.ok) return
            root.range = answer.value
            for (const read of [summaryRead, engagementRead, tracksRead, artistsRead]) read.retry()
        })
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
                    value: root.summary ? root.summary.playsText : "—"
                }
                OpsStatCard {
                    objectName: "activityUniqueTracksCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Tracks"
                    value: root.summary ? root.summary.tracksText : "—"
                }
                OpsStatCard {
                    objectName: "activityUniqueArtistsCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Unique Artists"
                    value: root.summary ? root.summary.artistsText : "—"
                }
                OpsStatCard {
                    objectName: "activityListeningTimeCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Listening Time"
                    value: root.summary ? root.summary.listeningText : "—"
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
                    value: root.engagement ? root.engagement.usersText : "—"
                }
                OpsStatCard {
                    objectName: "engagementPlaysPerUserCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Plays/User"
                    value: root.engagement ? root.engagement.playsPerUserText : "—"
                }
                OpsStatCard {
                    objectName: "engagementSessionCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 130
                    label: "Avg Session"
                    value: root.engagement ? root.engagement.sessionText : "—"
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
                            visible: root.topTracks.length > 0 || tracksRead.empty
                            width: parent.width
                            height: Math.max(120, Math.min(360, fittedHeight))
                            accessibleName: "Top tracks"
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
                            visible: root.topArtists.length > 0 || artistsRead.empty
                            width: parent.width
                            height: Math.max(120, Math.min(360, fittedHeight))
                            accessibleName: "Top artists"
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
