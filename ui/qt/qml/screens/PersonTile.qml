import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Somebody who shares this TV. The `note` says under the name what they are asked for, with its `icon`. While several
 * are chosen together, `chosen` says whether this one is among them.
 */
Focusable {
    id: root
    property string name: ""
    property string avatarUrl: ""
    property string note: ""
    /** A key of LucideIcons. */
    property string icon: ""
    property bool choosable: false
    property bool chosen: false

    readonly property alias nameText: nameLabel
    readonly property alias noteText: noteLabel
    readonly property alias avatar: avatar

    /** The menu of this person is asked for. */
    signal menuRequested()

    grows: false
    radius: Theme.radius.xl
    implicitWidth: Theme.tile.squareWidth
    implicitHeight: content.height + 2 * content.y
    width: implicitWidth
    height: implicitHeight

    Accessible.role: root.choosable ? Accessible.CheckBox : Accessible.Button
    Accessible.name: root.note.length > 0 ? root.name + ", " + root.note : root.name
    Accessible.checkable: root.choosable
    Accessible.checked: root.chosen
    Accessible.onPressAction: root.activated()
    Accessible.onToggleAction: root.activated()

    Rectangle {
        anchors.fill: parent
        radius: root.radius
        color: Theme.color.selected
        visible: root.chosen
    }

    TapHandler {
        acceptedButtons: Qt.RightButton
        onTapped: root.menuRequested()
    }

    Column {
        id: content
        y: 24
        width: root.width
        spacing: 20

        ArtworkImage {
            id: avatar
            anchors.horizontalCenter: parent.horizontalCenter
            width: 180
            height: 180
            radius: width / 2
            color: Theme.color.secondary
            // The server's own avatars are names of colours.
            source: /^https?:/.test(root.avatarUrl) ? root.avatarUrl : ""

            TypeText {
                anchors.centerIn: parent
                visible: avatar.bare
                text: NameLetters.initialOf(root.name)
                typeRole: Theme.text.hero
                color: Theme.color.secondaryForeground
            }
        }

        TypeText {
            id: nameLabel
            x: Theme.space.xs
            width: root.width - 2 * x
            text: root.name
            typeRole: Theme.text.body
            horizontalAlignment: Text.AlignHCenter
        }

        Row {
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.note.length > 0
            spacing: 10

            Icon {
                anchors.verticalCenter: parent.verticalCenter
                visible: root.icon.length > 0
                name: root.icon
                size: 32
                color: noteLabel.color
            }

            TypeText {
                id: noteLabel
                text: root.note
                typeRole: Theme.text.bodySm
                color: root.chosen ? Theme.color.stateMutedForeground : Theme.color.mutedForeground
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key !== Qt.Key_Menu && !(event.key === Qt.Key_F10 && event.modifiers & Qt.ShiftModifier)) return;
        root.menuRequested();
        event.accepted = true;
    }
}
