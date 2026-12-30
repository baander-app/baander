import QtQuick
import Baander.Theme

/** The names of those in a film or a series with their parts, as many whole lines as there is room for. */
Column {
    id: root
    property var credits: []
    /** The height that the list may take. */
    property real room: 0
    /** Smaller text for a narrow column, where the part follows the name and gives way to it. */
    property bool compact: false

    readonly property alias titleText: heading
    readonly property alias repeater: names
    readonly property QtObject nameRole: root.compact ? Theme.text.bodySm : Theme.text.body
    readonly property QtObject partRole: root.compact ? Theme.text.caption : Theme.text.bodySm
    readonly property int rowHeight: Math.ceil(root.nameRole.size * root.nameRole.lineHeight)
    readonly property int lines: Math.max(0, Math.floor((root.room - heading.implicitHeight) / (root.rowHeight + root.spacing)))
    readonly property bool hasCredits: Array.from(root.credits ?? []).length > 0
    /** What it takes to show the first two names. */
    readonly property int leastHeight: root.hasCredits ? Math.ceil(heading.implicitHeight) + 2 * (root.rowHeight + root.spacing) : 0
    readonly property bool hasNames: names.count > 0

    visible: root.hasNames
    spacing: Theme.space.xs

    TypeText {
        id: heading
        width: root.width
        text: "Cast"
        typeRole: Theme.text.subtitle
        Accessible.role: Accessible.Heading
        Accessible.name: text
    }

    Repeater {
        id: names
        model: Array.from(root.credits ?? []).slice(0, root.lines)

        Item {
            id: line
            required property var modelData
            width: root.width
            height: root.rowHeight

            TypeText {
                id: name
                width: root.compact ? Math.min(implicitWidth, line.width) : Math.floor(line.width * 0.45)
                height: line.height
                text: line.modelData.name || ""
                typeRole: root.nameRole
            }

            TypeText {
                x: name.width + Theme.space.sm
                width: Math.max(0, line.width - x)
                height: line.height
                visible: width >= Theme.space.xl
                text: line.modelData.castLine || ""
                typeRole: root.partRole
                color: Theme.color.mutedForeground
            }
        }
    }
}
