import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Owner metadata editor for a playlist: name, description and public visibility. A form without
 * edits follows `current`; one with edits keeps them and lets the user choose when the playlist
 * changes, because saving sends all three fields.
 */
DesktopPopup {
    id: root
    accessibleName: "Edit playlist"
    objectName: "musicEditPlaylistDialog"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    /** The version the form's edits are based on. */
    property var playlist: ({})
    /** The page's latest version of the playlist; empty while the page has none. */
    property var current: ({})
    property string name: ""
    property string description: ""
    property bool isPublic: false
    property bool busy: false
    property string errorMessage: ""

    readonly property string playlistPublicId: String(root.playlist.publicId || "")
    /** The version that arrived under unsaved edits, until the user chooses between the two. */
    property var newer: null
    readonly property bool conflict: root.newer !== null

    readonly property alias nameField: nameField
    readonly property alias descriptionField: descriptionField
    readonly property alias publicSwitch: publicSwitch
    readonly property alias saveButton: saveButton
    readonly property alias errorText: errorText
    readonly property alias conflictNotice: conflictNotice
    readonly property alias keepEditsButton: keepEditsButton
    readonly property alias useServerButton: useServerButton

    signal updated(string message)

    onCurrentChanged: root.receive()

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

    function fieldsOf(value) {
        return JSON.stringify([String(value.name || ""), String(value.description || ""), value.isPublic === true]);
    }

    function adopt(playlist) {
        root.playlist = playlist;
        root.name = String(playlist.name || "");
        root.description = String(playlist.description || "");
        root.isPublic = playlist.isPublic === true;
        root.newer = null;
    }

    function receive() {
        if (!root.visible || root.busy || String(root.current.publicId || "") !== root.playlistPublicId) return;
        const received = root.fieldsOf(root.current);
        if (received === root.fieldsOf(root.playlist)) return;
        const form = root.fieldsOf(root);
        if (form === root.fieldsOf(root.playlist) || form === received) root.adopt(root.current);
        else root.newer = root.current;
    }

    function keepEdits() {
        root.playlist = root.newer;
        root.newer = null;
    }

    function openFor(playlist) {
        root.adopt(playlist || ({}));
        root.errorMessage = "";
        root.busy = false;
        root.open();
    }

    function save() {
        if (root.busy || root.conflict) return;
        root.busy = true;
        root.errorMessage = "";
        actions.call("playlists.update", {
            publicId: root.playlistPublicId, name: root.name, description: root.description, isPublic: root.isPublic
        }, answer => {
            root.busy = false;
            if (!answer.ok) {
                root.errorMessage = answer.error;
                root.receive();
                return;
            }
            root.updated(answer.value.message);
            root.close();
        });
    }

    ClientActions { id: actions; client: root.client }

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
                accessibleName: "Public playlist"
                checked: root.isPublic
                enabled: !root.busy
                onToggled: function(checked) { root.isPublic = checked; }
            }
        }

        Column {
            id: conflictNotice
            objectName: "musicEditPlaylistConflict"
            width: parent.width
            visible: root.conflict
            spacing: 8

            DesktopText {
                width: parent.width
                text: "This playlist changed. Your edits are preserved."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.popoverForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                spacing: 8

                DesktopButton {
                    id: keepEditsButton
                    objectName: "musicEditPlaylistKeepEdits"
                    text: "Keep my edits"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.keepEdits()
                }

                DesktopButton {
                    id: useServerButton
                    objectName: "musicEditPlaylistUseServer"
                    text: "Use server values"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.adopt(root.newer)
                }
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
                enabled: !root.busy && !root.conflict
                onClicked: root.save()
            }
        }
    }
}
