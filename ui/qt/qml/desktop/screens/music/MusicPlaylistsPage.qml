import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The member's playlists and those shared with them, with a form for a new one. */
FocusScope {
    id: page
    objectName: "musicPlaylistsPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.playlists"
    property string title: "Playlists"
    property string subtitle: "Your playlists and playlists shared with you."

    property string actionError: ""
    property string statusMessage: ""
    property bool showCreate: false
    property string newName: ""
    property string newDescription: ""
    property bool isSmart: false
    property var smartRules: []
    property string createError: ""
    property string deleteTargetId: ""
    property string deleteTargetName: ""

    readonly property string state: stateView.state
    readonly property alias errorMessage: playlistsRead.errorMessage
    readonly property alias playlists: playlistsRead.rows
    readonly property alias createBusy: creating.busy

    readonly property alias read: playlistsRead
    readonly property alias createButton: createButton
    readonly property alias createPanel: createPanel
    readonly property alias nameField: nameField
    readonly property alias descriptionField: descriptionField
    readonly property alias smartCheck: smartCheck
    readonly property alias smartEditor: smartEditor
    readonly property alias createSubmitButton: createSubmitButton
    readonly property alias cancelCreateButton: cancelCreateButton
    readonly property alias stateView: stateView
    readonly property alias playlistsColumn: playlistsColumn
    readonly property alias actionErrorText: actionErrorText
    readonly property alias statusText: statusText
    readonly property alias deleteDialog: deleteDialog
    readonly property alias editDialog: editDialog

    function focusInitial() {
        if (page.state === "ready") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    function openCreateForm() {
        page.closeCreateForm();
        page.showCreate = true;
        Qt.callLater(() => nameField.focusInput());
    }

    function closeCreateForm() {
        DesktopKeys.closeForm(createPanel, () => createButton, () => {
            page.showCreate = false;
            page.createError = "";
            page.newName = "";
            page.newDescription = "";
            page.isSmart = false;
            page.smartRules = [];
            smartCheck.checked = false;
        });
    }

    function submitCreateForm() {
        if (createSubmitButton.enabled) page.createPlaylist();
    }

    function createPlaylist() {
        if (creating.busy) return;
        page.createError = "";
        page.actionError = "";
        page.statusMessage = "";
        creating.call("playlists.create", {
            name: page.newName, description: page.newDescription, isSmart: page.isSmart, smartRules: page.smartRules
        }, answer => {
            if (!answer.ok) {
                page.createError = answer.error;
                return;
            }
            page.statusMessage = answer.value.message;
            page.closeCreateForm();
        });
    }

    function requestDelete(playlist) {
        page.deleteTargetId = String(playlist.publicId || "");
        page.deleteTargetName = String(playlist.name || "");
        deleteDialog.open();
    }

    function confirmDelete() {
        if (deleting.busy) return;
        page.actionError = "";
        page.statusMessage = "";
        deleting.call("playlists.delete", { publicId: page.deleteTargetId }, answer => {
            if (answer.ok) page.statusMessage = answer.value.message;
            else page.actionError = answer.error;
        });
    }

    function openPlaylist(playlist) {
        if (playlist.publicId) page.navigate("/music/playlists/" + encodeURIComponent(String(playlist.publicId)));
    }

    function openEdit(playlist) {
        editDialog.openFor(playlist);
    }

    ClientRead {
        id: playlistsRead
        client: page.client
        name: "library.playlists"
        parameters: ({ viewer: page.auth ? String(page.auth.publicId || "") : "", all: true })
    }

    ClientActions { id: creating; client: page.client }
    ClientActions { id: deleting; client: page.client }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12

        DesktopPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopButton {
                id: createButton
                objectName: "musicPlaylistsCreate"
                text: page.showCreate ? "Cancel" : "New playlist"
                iconName: page.showCreate ? "close" : "plus"
                Accessible.expandable: true
                Accessible.expanded: page.showCreate
                size: "sm"
                variant: "primary"
                onClicked: {
                    if (page.showCreate) page.closeCreateForm();
                    else page.openCreateForm();
                }
            }
        }

        DesktopErrorText {
            id: actionErrorText
            objectName: "musicPlaylistsError"
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
        }

        DesktopText {
            id: statusText
            objectName: "musicPlaylistsStatus"
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        Rectangle {
            id: createPanel
            objectName: "musicPlaylistsCreatePanel"
            visible: page.showCreate
            width: parent.width
            height: visible ? createColumn.implicitHeight + 28 : 0
            color: DesktopTheme.color.card
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.lg
            Keys.onEscapePressed: if (cancelCreateButton.enabled) page.closeCreateForm()

            Column {
                id: createColumn
                x: 14
                y: 14
                width: Math.max(0, parent.width - 28)
                spacing: 10

                DesktopText {
                    text: "New playlist"
                    heading: true
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.cardForeground
                }

                DesktopTextField {
                    id: nameField
                    objectName: "musicPlaylistNameField"
                    width: parent.width
                    label: "Name"
                    maximumLength: 255
                    placeholderText: "Playlist name"
                    text: page.newName
                    readOnly: creating.busy
                    onTextChanged: page.newName = text
                    onAccepted: page.submitCreateForm()
                }

                DesktopTextField {
                    id: descriptionField
                    objectName: "musicPlaylistDescriptionField"
                    width: parent.width
                    label: "Description"
                    placeholderText: "Description (optional)"
                    text: page.newDescription
                    readOnly: creating.busy
                    onTextChanged: page.newDescription = text
                    onAccepted: page.submitCreateForm()
                }

                DesktopCheckBox {
                    id: smartCheck
                    objectName: "musicPlaylistSmartCheck"
                    text: "Smart playlist"
                    checked: page.isSmart
                    enabled: !creating.busy
                    onToggled: function(checked) { page.isSmart = checked; }
                }

                MusicSmartRuleEditor {
                    id: smartEditor
                    objectName: "musicPlaylistSmartEditor"
                    visible: page.isSmart
                    width: parent.width
                    height: visible ? implicitHeight : 0
                    rules: page.smartRules
                    client: page.client
                    disabled: creating.busy
                    onRulesEdited: function(rules) { page.smartRules = rules; }
                    onAccepted: page.submitCreateForm()
                }

                DesktopErrorText {
                    width: parent.width
                    text: page.createError
                    typeRole: DesktopTheme.text.caption
                }

                Row {
                    spacing: 8

                    DesktopButton {
                        id: createSubmitButton
                        objectName: "musicPlaylistCreateSubmit"
                        text: creating.busy ? "Creating..." : "Create"
                        variant: "primary"
                        size: "sm"
                        enabled: !creating.busy
                        onClicked: page.createPlaylist()
                    }

                    DesktopButton {
                        id: cancelCreateButton
                        objectName: "musicPlaylistCreateCancel"
                        text: "Cancel"
                        variant: "ghost"
                        size: "sm"
                        enabled: !creating.busy
                        onClicked: page.closeCreateForm()
                    }
                }
            }
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - y)

            MusicReadState {
                id: stateView
                anchors.fill: parent
                read: playlistsRead
                loadingText: "Loading playlists..."
                emptyTitle: "No playlists yet"
                emptyDescription: "Create a playlist to collect songs."
            }

            DesktopPageScrollArea {
                anchors.fill: parent
                router: page.router
                ready: page.state === "ready"
                visible: page.state === "ready"

                Column {
                    id: playlistsColumn
                    objectName: "musicPlaylistsList"
                    width: Math.max(0, parent.width)
                    spacing: 4

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: page.playlists }

                        delegate: FocusScope {
                            readonly property var playlist: JSON.parse(model.json)
                            readonly property string positionKey: String(playlist.publicId || "")
                            objectName: "musicPlaylistRow-" + index
                            width: playlistsColumn.width
                            height: DesktopTheme.scaled(56)
                            activeFocusOnTab: true

                            Accessible.role: Accessible.ListItem
                            Accessible.name: [String(playlist.name || "Playlist"), playlist.isShared ? "Shared with you" : "",
                                              playlist.isSmart === true ? "Smart" : "", playlist.detailText]
                                .filter(part => part).join(", ")
                            Accessible.onPressAction: page.openPlaylist(playlist)

                            Rectangle {
                                anchors.fill: parent
                                radius: DesktopTheme.radius.md
                                color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"
                            }

                            DesktopFocusRing { inset: true; controlRadius: DesktopTheme.radius.md }

                            Item {
                                anchors.left: parent.left
                                anchors.right: rowActions.left
                                anchors.top: parent.top
                                anchors.bottom: parent.bottom
                                anchors.leftMargin: 10
                                anchors.rightMargin: 8

                                MouseArea {
                                    id: rowMouse
                                    anchors.fill: parent
                                    acceptedButtons: Qt.LeftButton | Qt.RightButton
                                    hoverEnabled: true
                                    cursorShape: Qt.PointingHandCursor
                                    onPressed: mouse => {
                                        parent.forceActiveFocus();
                                        if (mouse.button === Qt.RightButton) copyMenu.openAt(parent, mouse.x, mouse.y);
                                    }
                                    onClicked: mouse => { if (mouse.button === Qt.LeftButton) page.openPlaylist(playlist); }
                                }

                                Column {
                                    anchors.verticalCenter: parent.verticalCenter
                                    width: parent.width
                                    spacing: 2

                                    Row {
                                        width: parent.width
                                        spacing: 8

                                        DesktopText {
                                            width: Math.min(implicitWidth, parent.width - badges.width - 8)
                                            text: String(playlist.name || "Playlist")
                                            typeRole: DesktopTheme.text.bodySm
                                            fontWeight: 500
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        Row {
                                            id: badges
                                            spacing: 6

                                            DesktopBadge {
                                                visible: playlist.isShared
                                                text: "Shared with you"
                                                variant: "info"
                                            }

                                            DesktopBadge {
                                                visible: playlist.isSmart === true
                                                text: "Smart"
                                                variant: "outline"
                                            }
                                        }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: playlist.detailText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                            }

                            Keys.onPressed: event => {
                                if (DesktopKeys.activates(event)) page.openPlaylist(playlist);
                                else if (DesktopKeys.opensMenu(event)) copyMenu.openAt(rowMouse.parent, rowMouse.width / 2, rowMouse.height);
                                else return;
                                event.accepted = true;
                            }

                            DesktopCopyMenu {
                                id: copyMenu
                                text: String(playlist.name || "Playlist")
                            }

                            Row {
                                id: rowActions
                                anchors.right: parent.right
                                anchors.rightMargin: 6
                                anchors.verticalCenter: parent.verticalCenter
                                spacing: 2

                                DesktopIconButton {
                                    objectName: "musicPlaylistEdit-" + index
                                    visible: playlist.isOwned
                                    iconName: "edit"
                                    tooltip: "Edit playlist"
                                    accessibleName: "Edit " + playlist.name
                                    size: "iconXs"
                                    variant: "ghost"
                                    onClicked: page.openEdit(playlist)
                                }

                                DesktopIconButton {
                                    objectName: "musicPlaylistDelete-" + index
                                    visible: playlist.isOwned
                                    iconName: "trash"
                                    tooltip: "Delete playlist"
                                    accessibleName: "Delete " + playlist.name
                                    size: "iconXs"
                                    variant: "ghost"
                                    onClicked: page.requestDelete(playlist)
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "musicPlaylistDeleteDialog"
        title: "Delete playlist"
        message: "Delete \"" + page.deleteTargetName + "\"? This cannot be undone."
        confirmText: "Delete"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: page.confirmDelete()
    }

    MusicEditPlaylistDialog {
        id: editDialog
        client: page.client
        current: page.playlists.find(playlist => String(playlist.publicId || "") === editDialog.playlistPublicId) || ({})
        onUpdated: message => page.statusMessage = message
    }
}
