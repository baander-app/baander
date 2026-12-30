import QtQuick
import Baander.Theme

/**
 * A song or another name in a list that is as wide as its page: its number or its cover, its title with a line below, and
 * its length at the right.
 */
Focusable {
    id: root
    property string title: ""
    property string subtitle: ""
    property string time: ""
    /** Its place on an album. What plays has bars there instead. */
    property string number: ""
    property bool hasCover: false
    property string artworkUrl: ""
    /** It is what the player has. */
    property bool playing: false
    property bool available: true

    readonly property int gap: Theme.space.sm + Theme.space.xs
    readonly property alias cover: cover
    readonly property alias titleText: titleLabel
    readonly property alias subtitleText: subtitleLabel
    readonly property alias timeText: timeLabel

    grows: false
    spaceActivates: false
    radius: Theme.radius.md
    implicitHeight: Theme.row.listHeight

    Accessible.role: Accessible.Button
    Accessible.name: [root.number, root.title, root.subtitle, root.time].filter(part => part.length > 0).join(", ")
    Accessible.description: root.playing ? "Playing" : root.available ? "" : "Not available"
    Accessible.focusable: true
    Accessible.focused: root.activeFocus
    Accessible.onPressAction: root.activated()

    Item {
        id: lead
        x: Theme.space.sm
        width: root.hasCover ? cover.width : root.number.length > 0 ? Theme.space.lg : 0
        height: root.height

        TypeText {
            anchors.fill: parent
            visible: root.number.length > 0 && !root.hasCover && !root.playing
            text: root.number
            typeRole: Theme.text.monoSm
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignRight
        }

        Row {
            visible: root.number.length > 0 && !root.hasCover && root.playing
            anchors.right: parent.right
            anchors.verticalCenter: parent.verticalCenter
            height: 28
            spacing: 4

            Repeater {
                model: [0.4, 1, 0.65]

                Rectangle {
                    required property real modelData
                    anchors.bottom: parent.bottom
                    width: 6
                    height: parent.height * modelData
                    color: Theme.color.accentText
                }
            }
        }

        ArtworkImage {
            id: cover
            objectName: "rowCover"
            y: Theme.space.xs
            width: root.height - 2 * Theme.space.xs
            height: cover.width
            visible: root.hasCover
            radius: Theme.radius.sm
            source: root.hasCover ? root.artworkUrl : ""
            standIn: NameLetters.initialOf(root.title)
        }
    }

    Column {
        x: lead.x + lead.width + (lead.width > 0 ? root.gap : 0)
        width: Math.max(0, timeLabel.x - x - (timeLabel.visible ? root.gap : 0))
        anchors.verticalCenter: parent.verticalCenter

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.body
            color: root.playing ? Theme.color.accentText : root.available ? Theme.color.foreground : Theme.color.mutedForeground
        }

        TypeText {
            id: subtitleLabel
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }
    }

    TypeText {
        id: timeLabel
        x: root.width - Theme.space.sm - width
        height: root.height
        visible: text.length > 0
        text: root.time
        typeRole: Theme.text.monoSm
        color: Theme.color.mutedForeground
    }
}
