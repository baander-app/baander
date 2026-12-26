import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Typography

/** Owner sharing controls for a playlist: collaborative toggle, collaborators, add/remove. */
DesktopPopup {
    id: root
    accessibleName: "Share playlist"
    objectName: "musicShareDialog"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var playlist: ({})
    property string errorMessage: ""
    property string newCollaborator: ""
    property string copyStatus: ""

    readonly property alias busy: actions.busy
    readonly property string playlistPublicId: String(root.playlist.publicId || "")
    readonly property string ownerPublicId: String(root.playlist.ownerPublicId || "")
    readonly property var collaborators: root.playlist.collaborators || []

    readonly property alias collaborativeSwitch: collaborativeSwitch
    readonly property alias collaboratorField: collaboratorField
    readonly property alias addButton: addButton
    readonly property alias errorText: errorText
    readonly property alias collaboratorRepeater: collaboratorRepeater

    signal updated(string message)

    width: parent && parent.width > 0 ? Math.min(540, parent.width - 48) : 540
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    padding: 20
    modal: true
    focus: true
    closePolicy: root.busy ? Popup.NoAutoClose : Popup.CloseOnEscape

    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    onOpened: {
        root.errorMessage = "";
        root.newCollaborator = "";
        root.copyStatus = "";
    }
    onPlaylistChanged: root.showCollaborative()

    /** Not the switch above it, which changes at once who may edit. */
    function firstControl() { return collaboratorField }

    function updateCollaborative(checked) {
        root.change("playlists.update", { isCollaborative: checked });
    }

    function addCollaborator() {
        root.change("playlists.addCollaborator", { userPublicId: root.newCollaborator }, () => root.newCollaborator = "");
    }

    function removeCollaborator(userPublicId) {
        root.change("playlists.removeCollaborator", { userPublicId: userPublicId });
    }

    function change(name, values, done) {
        if (actions.busy) return;
        root.errorMessage = "";
        actions.call(name, Object.assign({ publicId: root.playlistPublicId }, values), answer => {
            if (!answer.ok) {
                root.errorMessage = answer.error;
                root.showCollaborative();
                return;
            }
            if (done) done();
            root.updated(answer.value.message);
        });
    }

    /** A click on the switch ends its binding. The switch does not exist before the dialog first opens. */
    function showCollaborative() {
        if (collaborativeSwitch) collaborativeSwitch.checked = root.playlist.isCollaborative === true;
    }

    ClientActions { id: actions; client: root.client }

    contentItem: Column {
        width: 500
        spacing: 10

        DesktopText {
            width: parent.width
            text: "Share playlist"
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.popoverForeground
        }

        DesktopText {
            width: parent.width
            text: "Collaborators can see this playlist and, while collaboration is on, change its songs. Add one by the public id they share with you."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopText {
                width: Math.max(0, parent.width - collaborativeSwitch.width - 8)
                anchors.verticalCenter: parent.verticalCenter
                text: "Let collaborators edit"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.foreground
            }

            DesktopSwitch {
                id: collaborativeSwitch
                objectName: "musicShareCollaborativeSwitch"
                accessibleName: "Let collaborators edit"
                checked: root.playlist.isCollaborative === true
                enabled: !root.busy
                onToggled: function(checked) { root.updateCollaborative(checked); }
            }
        }

        DesktopText {
            text: "Collaborators"
            heading: true
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            visible: root.collaborators.length === 0
            text: "No collaborators yet."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        Column {
            width: parent.width
            spacing: 4

            Repeater {
                id: collaboratorRepeater
                model: root.collaborators

                delegate: Row {
                    id: collaboratorRow
                    readonly property string publicId: String(modelData.publicId)
                    readonly property string name: String(modelData.name)
                    width: parent ? parent.width : 0
                    spacing: 8

                    Column {
                        width: Math.max(0, parent.width - removeButton.width - 8)
                        anchors.verticalCenter: parent.verticalCenter

                        DesktopText {
                            width: parent.width
                            text: collaboratorRow.name
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }

                        DesktopText {
                            width: parent.width
                            text: collaboratorRow.publicId
                            typeRole: DesktopTheme.text.monoSm
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideMiddle
                        }
                    }

                    DesktopIconButton {
                        id: removeButton
                        objectName: "musicShareRemoveCollaborator-" + index
                        iconName: "close"
                        tooltip: "Remove " + collaboratorRow.name
                        size: "iconXs"
                        variant: "ghost"
                        enabled: !root.busy
                        onClicked: root.removeCollaborator(collaboratorRow.publicId)
                    }
                }
            }
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopTextField {
                id: collaboratorField
                objectName: "musicShareCollaboratorField"
                width: Math.max(120, parent.width - addButton.width - 8)
                placeholderText: "Paste a public id"
                text: root.newCollaborator
                readOnly: root.busy
                onTextChanged: root.newCollaborator = text
                onAccepted: if (addButton.enabled) root.addCollaborator()
            }

            DesktopButton {
                id: addButton
                objectName: "musicShareAddButton"
                text: "Add"
                size: "sm"
                variant: "primary"
                enabled: !root.busy && root.newCollaborator.trim().length > 0
                onClicked: root.addCollaborator()
            }
        }

        DesktopText {
            text: "Your public id"
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        Row {
            width: parent.width
            spacing: 8

            TextEdit {
                id: ownerIdEdit
                width: Math.max(0, parent.width - copyButton.width - 8)
                anchors.verticalCenter: parent.verticalCenter
                readOnly: true
                selectByMouse: true
                color: DesktopTheme.color.foreground
                font: Typography.inputFont(DesktopTheme.text.monoSm, DesktopTheme.font)
                text: root.ownerPublicId
                wrapMode: TextEdit.NoWrap
                clip: true
            }

            DesktopButton {
                id: copyButton
                objectName: "musicShareCopyIdButton"
                text: "Copy"
                size: "sm"
                variant: "outline"
                onClicked: {
                    ownerIdEdit.selectAll();
                    ownerIdEdit.copy();
                    root.copyStatus = "Copied to the clipboard.";
                }
            }
        }

        DesktopText {
            visible: root.copyStatus.length > 0
            text: root.copyStatus
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }

        DesktopErrorText {
            id: errorText
            objectName: "musicShareError"
            width: parent.width
            text: root.errorMessage
            typeRole: DesktopTheme.text.caption
        }

        Row {
            anchors.right: parent.right
            spacing: 8

            DesktopButton {
                objectName: "musicShareCloseButton"
                text: "Done"
                variant: "ghost"
                onClicked: root.close()
            }
        }
    }
}
