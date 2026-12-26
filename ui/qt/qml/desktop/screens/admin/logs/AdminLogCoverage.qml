import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What a log collection lacks: a heading with the number of issues, which opens the list of them. */
Rectangle {
    id: root
    property string title: ""
    property bool complete: true
    /** Rows of `{title, reasons}`; the title may be empty. */
    property var groups: []
    property bool open: false

    readonly property int issueCount: root.groups.reduce((sum, group) => sum + group.reasons.length, 0)
    readonly property string summary: (root.complete ? "" : "Incomplete · ") + root.issueCount
        + (root.issueCount === 1 ? " issue" : " issues")

    visible: !root.complete || root.issueCount > 0
    height: visible ? implicitHeight : 0
    implicitHeight: content.implicitHeight + 8
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.warning

    Column {
        id: content
        x: 4
        y: 4
        width: parent.width - 8
        spacing: 4

        DesktopButton {
            objectName: "logCoverageToggle"
            width: parent.width
            text: (root.title.length > 0 ? root.title + " · " : "") + root.summary
            iconName: root.open ? "chevron-up" : "chevron-down"
            alignment: Text.AlignLeft
            size: "sm"
            variant: "ghost"
            Accessible.expandable: true
            Accessible.expanded: root.open
            onClicked: root.open = !root.open
        }

        DesktopScrollArea {
            id: details
            width: parent.width
            height: Math.min(160, issues.implicitHeight)
            visible: root.open
            readable: true
            Accessible.role: Accessible.Grouping
            Accessible.name: "Collection issues"

            DesktopFocusRing { parent: details; control: details; inset: true }

            Column {
                id: issues
                x: 8
                width: parent.width - 16
                spacing: 4

                DesktopText {
                    visible: root.issueCount === 0
                    text: "No issue details were supplied."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
                Repeater {
                    model: root.open ? root.groups : []
                    delegate: Column {
                        readonly property var group: modelData
                        width: issues.width
                        spacing: 2
                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: group.title
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WrapAnywhere
                            elide: Text.ElideNone
                        }
                        Repeater {
                            model: group.reasons
                            delegate: DesktopText {
                                objectName: "logCoverageReason"
                                width: issues.width
                                text: modelData
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }
                    }
                }
            }
        }
    }
}
