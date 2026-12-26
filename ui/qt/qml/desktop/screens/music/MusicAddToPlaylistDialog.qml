import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Adds songs to an existing non-smart playlist or to a new one. Mirrors the web dialog: search playlists, add directly,
 * create-and-add. A toast says how it went.
 */
DesktopPopup {
    id: root
    accessibleName: "Add to playlist"
    objectName: "musicAddToPlaylistDialog"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var songIds: []
    property string songTitle: ""
    property string searchText: ""
    property string newName: ""
    /** It was opened to make a new playlist, so the field for its name has the focus. */
    property bool makesNew: false
    /** Why the songs were not added. */
    property string actionError: ""

    readonly property alias busy: actions.busy
    readonly property alias playlists: playlistsRead.rows
    readonly property string errorMessage: root.actionError || playlistsRead.errorMessage
    readonly property string state: playlistsRead.loading ? "loading" : (playlistsRead.errorMessage.length > 0 ? "error" : "ready")

    readonly property var filteredPlaylists: {
        const term = root.searchText.trim().toLowerCase();
        return root.playlists.filter(playlist => playlist.takesSongs && String(playlist.name || "").toLowerCase().includes(term));
    }

    readonly property alias searchField: searchField
    readonly property alias playlistList: playlistList
    readonly property alias newNameField: newNameField
    readonly property alias createButton: createButton
    readonly property alias errorText: errorText
    readonly property alias spinner: spinner

    signal added(string playlistPublicId, string playlistName)

    // A menu that owns the dialog fills one row or card of a page.
    parent: Overlay.overlay
    anchors.centerIn: parent
    width: parent ? Math.min(540, parent.width - 48) : 540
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

    function firstControl() { return root.makesNew ? newNameField : root.firstStopIn(root.contentItem); }

    /** `ids` is one song's public ID or a list of them. */
    function openFor(ids, title, makesNew = false) {
        root.makesNew = makesNew;
        root.songIds = Array.isArray(ids) ? ids : [String(ids || "")];
        root.songTitle = String(title || "");
        root.actionError = "";
        root.searchText = "";
        root.newName = "";
        root.open();
    }

    function addToPlaylist(playlistPublicId, playlistName) {
        if (actions.busy) return;
        root.actionError = "";
        actions.call("playlists.addSongs", { publicId: playlistPublicId, songIds: root.songIds }, answer => {
            if (answer.ok) root.finish(playlistPublicId, playlistName, answer.value.message);
            else root.actionError = answer.error;
        });
    }

    function createAndAdd() {
        if (actions.busy) return;
        root.actionError = "";
        actions.call("playlists.create", { name: root.newName, songIds: root.songIds }, answer => {
            // The notice says that the playlist is there and the songs are not in it.
            if (!answer.ok || answer.value.notice) root.actionError = answer.error || answer.value.notice;
            else root.finish(String(answer.value.playlist.publicId), String(answer.value.playlist.name), answer.value.message);
        });
    }

    function finish(playlistPublicId, playlistName, message) {
        DesktopToasts.success(message);
        root.added(playlistPublicId, playlistName);
        root.close();
    }

    ClientActions { id: actions; client: root.client }

    contentItem: Column {
        width: 496
        spacing: 10

        ClientRead {
            id: playlistsRead
            client: root.client
            active: root.visible
            name: "library.playlists"
            parameters: ({ viewer: root.auth ? String(root.auth.publicId || "") : "", all: true })
        }

        DesktopText {
            width: parent.width
            text: "Add to Playlist"
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.popoverForeground
        }

        DesktopText {
            width: parent.width
            text: root.songTitle.length > 0
                ? "Choose an existing playlist or create a new one for " + root.songTitle + "."
                : "Choose an existing playlist or create a new one."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopTextField {
            id: searchField
            objectName: "musicAddToPlaylistSearch"
            width: parent.width
            placeholderText: "Search playlists..."
            text: root.searchText
            onTextChanged: root.searchText = text
        }

        Item {
            width: parent.width
            height: 204

            DesktopSpinner {
                id: spinner
                anchors.centerIn: parent
                visible: root.state === "loading"
                width: 22
                height: 22
            }

            Column {
                anchors.centerIn: parent
                visible: root.state === "error"
                spacing: 6

                DesktopErrorText {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: Math.min(400, parent.width)
                    text: playlistsRead.errorMessage
                    horizontalAlignment: Text.AlignHCenter
                }

                DesktopButton {
                    anchors.horizontalCenter: parent.horizontalCenter
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: playlistsRead.retry()
                }
            }

            DesktopText {
                anchors.centerIn: parent
                visible: root.state === "ready" && root.filteredPlaylists.length === 0
                text: root.playlists.length > 0 && root.searchText.length > 0 ? "No playlist matches your search." : "No playlists yet. Create one below."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            FocusReveal { view: playlistList }

            ListView {
                id: playlistList
                anchors.fill: parent
                visible: root.state === "ready"
                clip: true
                spacing: 2
                model: root.filteredPlaylists
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                ArrowGroup {}

                delegate: FocusScope {
                    readonly property string playlistId: String(modelData.publicId || "")
                    readonly property string playlistName: String(modelData.name || "")
                    width: playlistList.width
                    height: DesktopTheme.scaled(38)
                    activeFocusOnTab: true

                    function choose() {
                        if (!actions.busy) root.addToPlaylist(playlistId, playlistName);
                    }

                    Accessible.role: Accessible.ListItem
                    Accessible.name: playlistName + ", " + modelData.songsText
                    Accessible.onPressAction: choose()

                    Keys.onPressed: event => {
                        if (!DesktopKeys.presses(event)) return;
                        choose();
                        event.accepted = true;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: DesktopTheme.radius.md
                        color: rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent"
                    }

                    DesktopFocusRing { inset: true; controlRadius: DesktopTheme.radius.md }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 10
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: playlistName + "  ·  " + modelData.songsText
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    MouseArea {
                        id: rowMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        enabled: !actions.busy
                        cursorShape: Qt.PointingHandCursor
                        onClicked: choose()
                    }
                }
            }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopTextField {
                id: newNameField
                objectName: "musicAddToPlaylistNewName"
                width: Math.max(120, parent.width - createButton.width - 8)
                maximumLength: 255
                placeholderText: "New playlist name"
                text: root.newName
                onTextChanged: root.newName = text
                onAccepted: if (createButton.enabled) root.createAndAdd()
            }

            DesktopButton {
                id: createButton
                objectName: "musicAddToPlaylistCreate"
                text: "Create"
                iconName: "plus"
                size: "sm"
                variant: "primary"
                enabled: !actions.busy && root.newName.trim().length > 0
                onClicked: root.createAndAdd()
            }
        }

        DesktopErrorText {
            id: errorText
            objectName: "musicAddToPlaylistError"
            width: parent.width
            text: root.actionError
            typeRole: DesktopTheme.text.caption
        }

        Row {
            anchors.right: parent.right
            spacing: 8

            DesktopButton {
                objectName: "musicAddToPlaylistCancel"
                text: "Close"
                variant: "ghost"
                onClicked: root.close()
            }
        }
    }
}
