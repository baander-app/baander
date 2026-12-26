import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Member rows of one running party with a Remove action per member. */
Column {
    id: root

    property var party: null

    readonly property var members: root.party && root.party.members && root.party.members.length !== undefined ? root.party.members : []

    signal removeMemberRequested(string partyId, string userId, string memberName)

    width: parent ? parent.width : 0
    spacing: 4

    DesktopText {
        visible: root.members.length === 0
        text: "No members"
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }

    DesktopRowModel { id: memberRows; items: root.members; keyField: "userId" }

    Repeater {
        model: memberRows
        delegate: Rectangle {
            readonly property var member: JSON.parse(model.json)
            width: root.width
            height: DesktopTheme.scaled(38)
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.secondary

            RowLayout {
                anchors.fill: parent
                anchors.leftMargin: 10
                anchors.rightMargin: 6
                spacing: 10
                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 40
                    Layout.alignment: Qt.AlignVCenter
                    text: String(member.name || "")
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
                DesktopText {
                    Layout.preferredWidth: DesktopTheme.scaled(140)
                    Layout.alignment: Qt.AlignVCenter
                    text: member.text
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
                DesktopButton {
                    objectName: "partyRemoveMember-" + String(member.userId)
                    Layout.alignment: Qt.AlignVCenter
                    text: "Remove"
                    Accessible.name: text + ": " + String(member.name || "")
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.removeMemberRequested(String(root.party ? root.party.publicId : ""),
                        String(member.userId || ""), String(member.name || ""))
                }
            }
        }
    }
}
