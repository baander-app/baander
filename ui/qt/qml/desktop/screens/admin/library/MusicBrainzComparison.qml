import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What a match with a MusicBrainz candidate would set, in one list: the fields of the item, each of its songs beside
 * the track of the release with the changes below it, and the artists it merges or removes. The list draws only the
 * rows in view, as an album can have hundreds of tracks.
 */
ListView {
    id: root
    /** The rows of `musicMatch.rows`. */
    property var entries: []
    /** Which rows and artists are ticked, by key. */
    property var ticks: ({})
    /** The keys of the merges and removals that the ticked rows allow. */
    property var artistActions: []
    property bool busy: false

    readonly property bool wide: root.width >= 600

    signal ticked(string key, bool on)

    clip: true
    boundsBehavior: Flickable.StopAtBounds
    // Its own keys would go to rows without a tick.
    keyNavigationEnabled: false
    highlightFollowsCurrentItem: false
    model: root.entries.length
    ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
    onEntriesChanged: root.positionViewAtBeginning()

    ArrowGroup {}
    FocusReveal {
        view: root
        margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
    }

    component Words: DesktopText {
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.foreground
        wrapMode: Text.Wrap
        elide: Text.ElideNone
    }

    component Tick: DesktopCheckBox {
        id: tick
        property string key: ""
        objectName: "mbTick-" + key
        checked: root.ticks[key] === true
        onToggled: on => {
            // The box has set `checked` itself, which ended the binding.
            tick.checked = Qt.binding(() => root.ticks[tick.key] === true)
            root.ticked(tick.key, on)
        }
    }

    component TrackSide: Item {
        id: side
        property var track: null
        property string missing: ""
        height: DesktopTheme.scaled(20)
        DesktopText {
            id: position
            width: DesktopTheme.scaled(34)
            visible: side.track !== null
            text: side.track ? side.track.position : ""
            typeRole: DesktopTheme.text.caption
            mono: true
            color: DesktopTheme.color.mutedForeground
            anchors.verticalCenter: parent.verticalCenter
        }
        DesktopText {
            anchors.left: side.track ? position.right : parent.left
            anchors.right: length.left
            anchors.rightMargin: 8
            anchors.verticalCenter: parent.verticalCenter
            text: side.track ? side.track.title : side.missing
            typeRole: DesktopTheme.text.bodySm
            color: side.track ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
        DesktopText {
            id: length
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            text: side.track ? side.track.length : ""
            typeRole: DesktopTheme.text.caption
            mono: true
            color: DesktopTheme.color.mutedForeground
        }
    }

    delegate: Loader {
        id: row
        readonly property var entry: root.entries[index] || ({})
        /** An artist action that a credits row no longer allows takes no room. */
        readonly property bool shown: entry.kind === "action" ? root.artistActions.includes(entry.key)
            : (entry.ofActions !== true || root.artistActions.length > 0)
        /** The two sides of a row start here; the tick and the label stand before them where there is room. */
        readonly property real start: entry.kind === "track" || (entry.kind === "heads" && entry.ofTrack) ? 0 : (root.wide ? 170 : 24)
        readonly property real sideWidth: (width - start - 24) / 2
        width: root.width - 12
        height: shown && item ? item.implicitHeight : 0
        visible: shown
        sourceComponent: ({ section: sectionRow, note: noteRow, heads: headsRow, track: trackRow, change: changeRow, action: actionRow })[entry.kind]
    }

    Component {
        id: sectionRow
        Item {
            implicitHeight: DesktopTheme.scaled(34)
            DesktopText {
                anchors.bottom: parent.bottom
                anchors.bottomMargin: 6
                text: parent.parent.entry.text
                heading: true
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.foreground
            }
        }
    }

    Component {
        id: noteRow
        Item {
            implicitHeight: note.implicitHeight + 8
            Words {
                id: note
                x: parent.parent.entry.ofTrack ? 34 : 0
                width: parent.width - x
                text: parent.parent.entry.text
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
        }
    }

    Component {
        id: headsRow
        Item {
            id: heads
            readonly property var row: parent
            implicitHeight: DesktopTheme.scaled(24)
            DesktopText {
                x: heads.row.start
                text: heads.row.entry.left
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
            DesktopText {
                x: heads.row.start + heads.row.sideWidth + 24
                text: heads.row.entry.right
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }
        }
    }

    Component {
        id: trackRow
        Item {
            id: track
            readonly property var row: parent
            implicitHeight: DesktopTheme.scaled(34)
            Rectangle { width: parent.width; height: 1; color: DesktopTheme.color.border }
            TrackSide {
                y: 8
                width: track.row.sideWidth
                track: track.row.entry.song
                missing: "Not in your library"
            }
            TrackSide {
                x: track.row.sideWidth + 24
                y: 8
                width: track.row.sideWidth
                track: track.row.entry.release
                missing: "No track on this release"
            }
            DesktopIcon {
                x: track.row.sideWidth + 5
                y: 11
                name: "chevron-right"
                size: 14
                tone: "muted"
            }
        }
    }

    Component {
        id: changeRow
        Item {
            id: change
            readonly property var row: parent
            readonly property var entry: row.entry
            readonly property real valueY: root.wide ? 4 : tick.height + 4
            implicitHeight: Math.max(tick.height + (tag.visible && root.wide ? tag.implicitHeight : 0), valueY + current.implicitHeight, valueY + proposed.implicitHeight) + 8

            Tick {
                id: tick
                key: change.entry.key
                y: 4
                width: root.wide ? change.row.start - 8 : parent.width
                text: change.entry.label
                accessibleName: change.entry.name
                Accessible.description: "Current: " + change.entry.current + ", MusicBrainz: " + change.entry.proposed
                enabled: !root.busy && change.entry.tag.length === 0
            }
            DesktopText {
                id: tag
                x: root.wide ? 24 : parent.width - width
                y: root.wide ? tick.y + tick.height : tick.y
                visible: change.entry.tag.length > 0
                text: change.entry.tag
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
            Words {
                id: current
                x: change.row.start
                y: change.valueY
                width: change.row.sideWidth
                text: change.entry.current
                mono: change.entry.mono && text !== "None"
                color: DesktopTheme.color.mutedForeground
            }
            DesktopIcon {
                x: change.row.start + change.row.sideWidth + 5
                y: change.valueY + 3
                name: "chevron-right"
                size: 14
                tone: "muted"
            }
            Words {
                id: proposed
                x: change.row.start + change.row.sideWidth + 24
                y: change.valueY
                width: change.row.sideWidth
                text: change.entry.proposed
                mono: change.entry.mono && text !== "None"
            }
        }
    }

    Component {
        id: actionRow
        Item {
            id: action
            readonly property var entry: parent.entry
            implicitHeight: actionTick.height + actionNote.implicitHeight + 14
            Tick {
                id: actionTick
                key: action.entry.key
                y: 4
                width: parent.width
                text: action.entry.text
                accessibleName: text
                enabled: !root.busy
            }
            Words {
                id: actionNote
                x: 24
                y: actionTick.y + actionTick.height + 2
                width: parent.width - 24
                text: action.entry.note
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
        }
    }
}
