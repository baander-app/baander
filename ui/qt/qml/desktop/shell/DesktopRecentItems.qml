import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The sidebar's five items played last in one media type. A row opens its album, song or movie. */
Item {
    id: root
    property var client: null
    property string media: "music"
    /** Podcasts and audiobooks have Continue Listening on their start pages, and nothing is played in Reading. */
    readonly property bool offered: !["podcasts", "audiobooks", "ebooks"].includes(root.media)

    /** Rows `{ title, subtitle, time, artwork, path }`. The ones of another media type or account go at once. */
    readonly property var items: recentRead.loading ? [] : recentRead.rows.map(row => ({
        title: row.title, subtitle: row.subtitle, artwork: row.artworkUrl,
        time: DesktopRelativeTime.format(row.lastPlayedAt), path: root.pathOf(row)
    }))
    /** `loading`, `ready` or `error`. */
    readonly property string status: recentRead.loading ? "loading" : (recentRead.errorMessage.length > 0 ? "error" : "ready")

    signal openRequested(string path)

    implicitHeight: column.implicitHeight

    /** Drops the shown items and reads those of the account that has signed in. */
    function restart() { recentRead.retry(); }

    function pathOf(row) {
        const roots = { album: "/music/albums/", song: "/music/songs/", movie: "/movies/" };
        return row.openKind in roots ? roots[row.openKind] + encodeURIComponent(row.openId) : "";
    }

    ClientRead {
        id: recentRead
        client: root.client
        name: "activity.recent"
        active: root.offered
        parameters: ({ mediaType: root.media, limit: 5 })
    }

    Column {
        id: column
        width: root.width
        spacing: 2

        Item {
            width: parent.width
            height: DesktopTheme.scaled(24)

            DesktopText {
                x: 12
                anchors.verticalCenter: parent.verticalCenter
                text: "RECENT"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
        }

        DesktopText {
            objectName: "sidebarRecentMessage"
            x: 12
            width: root.width - 24
            visible: root.items.length === 0
            text: root.status === "loading" ? "Loading recent items…"
                : (root.status === "error" ? "Recent items could not be loaded" : "Nothing played yet")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            model: root.items
            delegate: FocusScope {
                id: row
                readonly property string title: modelData.title
                readonly property string subtitle: modelData.subtitle
                readonly property string time: modelData.time
                objectName: "sidebarRecent-" + index
                x: 8
                width: root.width - 16
                height: DesktopTheme.scaled(40)
                enabled: modelData.path.length > 0
                activeFocusOnTab: true

                readonly property color secondaryColor: rowMouse.containsMouse
                    ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground

                function activate() { root.openRequested(modelData.path); }

                Accessible.role: Accessible.ListItem
                Accessible.name: [row.title, row.subtitle, row.time].filter(part => part.length > 0).join(", ")
                Accessible.onPressAction: row.activate()

                Keys.onPressed: event => {
                    if (!DesktopKeys.presses(event)) return
                    row.activate()
                    event.accepted = true
                }

                Rectangle {
                    anchors.fill: parent
                    radius: DesktopTheme.radius.md
                    color: rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent"
                }

                DesktopFocusRing { inset: true; controlRadius: DesktopTheme.radius.md }

                DesktopArtwork {
                    id: thumbnail
                    x: 4
                    anchors.verticalCenter: parent.verticalCenter
                    width: 32
                    height: 32
                    radius: DesktopTheme.radius.sm
                    source: modelData.artwork
                    iconName: root.media === "movies" ? "movies" : "music"
                    iconSize: 14
                }

                Column {
                    anchors.left: thumbnail.right
                    anchors.leftMargin: 8
                    anchors.right: parent.right
                    anchors.rightMargin: 6
                    anchors.verticalCenter: parent.verticalCenter

                    DesktopText {
                        width: parent.width
                        text: row.title
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.sidebarForeground
                    }

                    Item {
                        width: parent.width
                        height: timeLabel.implicitHeight

                        DesktopText {
                            anchors.left: parent.left
                            anchors.right: timeLabel.left
                            anchors.rightMargin: timeLabel.width > 0 ? 6 : 0
                            text: row.subtitle
                            typeRole: DesktopTheme.text.caption
                            color: row.secondaryColor
                        }

                        DesktopText {
                            id: timeLabel
                            anchors.right: parent.right
                            text: row.time
                            typeRole: DesktopTheme.text.caption
                            color: row.secondaryColor
                        }
                    }
                }

                MouseArea {
                    id: rowMouse
                    anchors.fill: parent
                    hoverEnabled: true
                    cursorShape: Qt.PointingHandCursor
                    onClicked: row.activate()
                }
            }
        }
    }
}
