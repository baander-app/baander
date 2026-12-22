import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Member rows of one running party with a Remove action per member. */
Column {
    id: root

    property var party: null

    readonly property var members: root.party && root.party.members && root.party.members.length !== undefined ? root.party.members : []

    readonly property var states: ({ following: "Following", stepped_out: "Stepped out", away: "Away" })

    signal removeMemberRequested(string partyId, string userId, string memberName)

    width: parent ? parent.width : 0
    spacing: 4

    DesktopText {
        visible: root.members.length === 0
        text: "No members"
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }

    Repeater {
        model: root.members
        delegate: Rectangle {
            width: root.width
            height: 38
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
                    text: String(modelData.name || "")
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
                DesktopText {
                    Layout.preferredWidth: 140
                    Layout.alignment: Qt.AlignVCenter
                    text: (String(modelData.role || "") === "host" ? "Host" : "Member")
                        + " · " + (root.states[modelData.state] || String(modelData.state || ""))
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
                DesktopButton {
                    objectName: "partyRemoveMember-" + String(modelData.userId)
                    Layout.alignment: Qt.AlignVCenter
                    text: "Remove"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.removeMemberRequested(String(root.party ? root.party.publicId : ""),
                        String(modelData.userId || ""), String(modelData.name || ""))
                }
            }
        }
    }
}
