import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Who takes part in a party, with what its host may do with each of the others. */
Column {
    id: root
    /** The members as `party.session` describes them. */
    property var members: []
    property bool busy: false
    /** The account has stepped out of the party on this device or on the server. */
    property bool steppedOut: false
    /** The member whose menu is open. */
    property var chosen: null
    readonly property alias count: repeater.count
    readonly property alias menu: menu

    signal hostRequested(var member)
    signal removeRequested(var member)
    signal returnRequested()

    spacing: 2

    function openMenu(member, button) {
        root.chosen = member;
        const point = button.mapToItem(root, 0, button.height + 4);
        menu.showAt(point.x + button.width - menu.width, point.y);
    }

    function itemAt(index) { return repeater.itemAt(index); }

    Repeater {
        id: repeater
        // Rows by their number keep their focus while the members' state changes.
        model: root.members.length

        delegate: RowLayout {
            id: row
            readonly property var member: root.members[index] || ({})
            readonly property alias actionsButton: actionsButton
            width: root.width
            height: DesktopTheme.scaled(44)
            spacing: 8

            Column {
                Layout.fillWidth: true
                Layout.minimumWidth: 0
                spacing: 2

                Row {
                    width: parent.width
                    spacing: 6

                    DesktopText {
                        width: Math.min(implicitWidth, parent.width - (hostBadge.visible ? hostBadge.width + 6 : 0)
                            - (selfBadge.visible ? selfBadge.width + 6 : 0))
                        anchors.verticalCenter: parent.verticalCenter
                        text: String(row.member.displayName || "Member")
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopBadge {
                        id: hostBadge
                        visible: row.member.role === "host"
                        text: "Host"
                        variant: "secondary"
                    }

                    DesktopBadge {
                        id: selfBadge
                        visible: row.member.isSelf === true
                        text: "You"
                        variant: "outline"
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: text.length > 0
                    text: String(row.member.stateLabel || "")
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
            }

            DesktopButton {
                visible: row.member.isSelf === true && root.steppedOut
                text: "Back to the party"
                size: "sm"
                variant: "outline"
                enabled: !root.busy
                onClicked: root.returnRequested()
            }

            DesktopIconButton {
                id: actionsButton
                objectName: "partyMemberActions-" + String(row.member.userId || "")
                visible: row.member.mayBeRemoved === true
                enabled: !root.busy
                iconName: "more"
                tooltip: "Actions for " + String(row.member.displayName || "Member")
                size: "iconSm"
                variant: "ghost"
                onClicked: root.openMenu(row.member, actionsButton)
            }
        }
    }

    DesktopMenu {
        id: menu
        objectName: "partyMemberMenu"
        accessibleName: root.chosen !== null ? String(root.chosen.displayName || "Member") : ""
        baseWidth: DesktopTheme.scaled(200)
        model: root.chosen === null ? [] : [
            { id: "host", label: "Make host", enabled: root.chosen.mayBecomeHost },
            { id: "remove", label: "Remove from party", icon: "trash", danger: true }
        ]
        onTriggered: id => {
            if (id === "host") root.hostRequested(root.chosen);
            else root.removeRequested(root.chosen);
        }
    }
}
