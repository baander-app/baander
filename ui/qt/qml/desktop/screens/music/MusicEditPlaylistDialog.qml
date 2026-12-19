import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Owner metadata editor for a playlist: name, description and public visibility. */
Popup {
    id: root
    objectName: "musicEditPlaylistDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var playlist: ({})
    property string name: ""
    property string description: ""
    property bool isPublic: false
    property bool busy: false
    property string errorMessage: ""

    readonly property string playlistPublicId: String(root.playlist.publicId || "")

    readonly property alias nameField: nameField
    readonly property alias descriptionField: descriptionField
    readonly property alias publicSwitch: publicSwitch
    readonly property alias saveButton: saveButton
    readonly property alias errorText: errorText

    signal updated()

    width: parent && parent.width > 0 ? Math.min(520, parent.width - 48) : 520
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

    function openFor(playlist) {
        const value = playlist || ({});
        root.playlist = value;
        root.name = String(value.name || "");
        root.description = String(value.description || "");
        root.isPublic = value.isPublic === true;
        root.errorMessage = "";
        root.busy = false;
        root.open();
    }

    function save() {
        const trimmedName = root.name.trim();
        if (trimmedName.length === 0) {
            root.errorMessage = "Playlist name cannot be empty.";
            return;
        }
        if (trimmedName.length > 255) {
            root.errorMessage = "Playlist name must be 255 characters or fewer.";
            return;
        }
        if (root.description.length > 2000) {
            root.errorMessage = "Description must be 2000 characters or fewer.";
            return;
        }
        if (root.busy) return;
        root.busy = true;
        root.errorMessage = "";
        helper.patch("/api/playlists/" + encodeURIComponent(root.playlistPublicId), {
            name: trimmedName,
            description: root.description.trim().length > 0 ? root.description.trim() : null,
            isPublic: root.isPublic
        }, function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The playlist could not be updated.");
                return;
            }
            root.updated();
            root.close();
        });
    }

    MusicApi {
        id: helper
        api: root.api
    }

    contentItem: Column {
        width: 480
        spacing: 10

        DesktopText {
            width: parent.width
            text: "Edit playlist"
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.popoverForeground
        }

        DesktopTextField {
            id: nameField
            objectName: "musicEditPlaylistName"
            width: parent.width
            label: "Name"
            maximumLength: 255
            text: root.name
            readOnly: root.busy
            onTextChanged: root.name = text
        }

        DesktopTextArea {
            id: descriptionField
            objectName: "musicEditPlaylistDescription"
            width: parent.width
            label: "Description"
            placeholderText: "Description (optional)"
            text: root.description
            readOnly: root.busy
            onTextChanged: root.description = text
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopText {
                width: Math.max(0, parent.width - publicSwitch.width - 8)
                anchors.verticalCenter: parent.verticalCenter
                text: "Public playlist"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.foreground
            }

            DesktopSwitch {
                id: publicSwitch
                objectName: "musicEditPlaylistPublicSwitch"
                checked: root.isPublic
                enabled: !root.busy
                onToggled: function(checked) { root.isPublic = checked; }
            }
        }

        DesktopText {
            id: errorText
            objectName: "musicEditPlaylistError"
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
                objectName: "musicEditPlaylistCancel"
                text: "Cancel"
                variant: "ghost"
                onClicked: root.close()
            }

            DesktopButton {
                id: saveButton
                objectName: "musicEditPlaylistSave"
                text: "Save"
                variant: "primary"
                enabled: !root.busy
                onClicked: root.save()
            }
        }
    }
}
