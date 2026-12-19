import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Owner sharing controls for a playlist: collaborative toggle, collaborators, add/remove. */
Popup {
    id: root
    objectName: "musicShareDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var playlist: ({})
    property bool busy: false
    property string errorMessage: ""
    property string newCollaborator: ""
    property string copyStatus: ""

    readonly property string playlistPublicId: String(root.playlist.publicId || "")
    readonly property string ownerPublicId: String(root.playlist.ownerPublicId || "")
    readonly property var collaboratorIds: Array.isArray(root.playlist.collaboratorPublicIds) ? root.playlist.collaboratorPublicIds : []

    readonly property alias collaborativeSwitch: collaborativeSwitch
    readonly property alias collaboratorField: collaboratorField
    readonly property alias addButton: addButton
    readonly property alias errorText: errorText
    readonly property alias collaboratorRepeater: collaboratorRepeater

    signal updated()

    width: parent && parent.width > 0 ? Math.min(540, parent.width - 48) : 540
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    padding: 20
    modal: true
    focus: true
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside

    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    onOpened: {
        root.busy = false;
        root.errorMessage = "";
        root.newCollaborator = "";
        root.copyStatus = "";
    }
    onPlaylistChanged: {
        if (collaborativeSwitch) collaborativeSwitch.checked = root.playlist.isCollaborative === true;
    }

    function openFor(playlist) {
        root.playlist = playlist || ({});
        root.open();
    }

    function updateCollaborative(checked) {
        if (root.busy || root.playlistPublicId.length === 0) return;
        root.busy = true;
        root.errorMessage = "";
        helper.patch("/api/playlists/" + encodeURIComponent(root.playlistPublicId),
                     { isCollaborative: checked }, function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The playlist could not be updated.");
                return;
            }
            root.updated();
        });
    }

    function addCollaborator() {
        const candidate = root.newCollaborator.trim();
        if (candidate.length === 0) {
            root.errorMessage = "Enter a collaborator public id.";
            return;
        }
        if (root.busy) return;
        root.busy = true;
        root.errorMessage = "";
        helper.put("/api/playlists/" + encodeURIComponent(root.playlistPublicId) +
                   "/collaborators/" + encodeURIComponent(candidate), {}, function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The collaborator could not be added.");
                return;
            }
            root.newCollaborator = "";
            root.updated();
        });
    }

    function removeCollaborator(userPublicId) {
        if (root.busy) return;
        root.busy = true;
        root.errorMessage = "";
        helper.remove("/api/playlists/" + encodeURIComponent(root.playlistPublicId) +
                      "/collaborators/" + encodeURIComponent(String(userPublicId)), function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The collaborator could not be removed.");
                return;
            }
            root.updated();
        });
    }

    MusicApi {
        id: helper
        api: root.api
    }

    contentItem: Column {
        width: 500
        spacing: 10

        DesktopText {
            width: parent.width
            text: "Share playlist"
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
                checked: root.playlist.isCollaborative === true
                enabled: !root.busy
                onToggled: function(checked) { root.updateCollaborative(checked); }
            }
        }

        DesktopText {
            text: "Collaborators"
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            visible: root.collaboratorIds.length === 0
            text: "No collaborators yet."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        Column {
            width: parent.width
            spacing: 4

            Repeater {
                id: collaboratorRepeater
                model: root.collaboratorIds

                delegate: Row {
                    readonly property string collaboratorId: String(modelData)
                    width: parent ? parent.width : 0
                    spacing: 8

                    DesktopText {
                        width: Math.max(0, parent.width - removeButton.width - 8)
                        anchors.verticalCenter: parent.verticalCenter
                        text: collaboratorId
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideMiddle
                    }

                    DesktopIconButton {
                        id: removeButton
                        objectName: "musicShareRemoveCollaborator-" + index
                        iconName: "close"
                        tooltip: "Remove " + collaboratorId
                        size: "iconXs"
                        variant: "ghost"
                        enabled: !root.busy
                        onClicked: root.removeCollaborator(collaboratorId)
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
                onAccepted: root.addCollaborator()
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
                font.family: DesktopTheme.font.mono
                font.pixelSize: DesktopTheme.text.caption.size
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

        DesktopText {
            id: errorText
            objectName: "musicShareError"
            width: parent.width
            visible: root.errorMessage.length > 0
            text: root.errorMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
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
