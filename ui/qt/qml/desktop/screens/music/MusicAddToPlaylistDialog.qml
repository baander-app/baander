import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Adds a song, or the songs of an album, to an existing non-smart playlist or to a new one.
 * Mirrors the web dialog: search playlists, add directly, create-and-add.
 */
Popup {
    id: root
    objectName: "musicAddToPlaylistDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var host: null
    property var songIds: []
    property string songTitle: ""
    property var playlists: []
    property string searchText: ""
    property string newName: ""
    property string state: "loading"
    property string errorMessage: ""
    property bool busy: false
    property int generation: 0

    readonly property var filteredPlaylists: {
        const list = Array.isArray(root.playlists) ? root.playlists : [];
        const term = root.searchText.trim().toLowerCase();
        const out = [];
        for (let i = 0; i < list.length; ++i) {
            const playlist = list[i] || {};
            if (playlist.isSmart === true) continue;
            const name = String(playlist.name || "");
            if (term.length > 0 && name.toLowerCase().indexOf(term) < 0) continue;
            out.push(playlist);
        }
        return out;
    }

    readonly property alias searchField: searchField
    readonly property alias playlistList: playlistList
    readonly property alias newNameField: newNameField
    readonly property alias createButton: createButton
    readonly property alias errorText: errorText
    readonly property alias spinner: spinner

    signal added(string playlistPublicId, string playlistName)

    readonly property var hostItem: {
        if (root.host && root.host.width > 0) return root.host;
        return root.parent;
    }
    width: root.hostItem && root.hostItem.width > 0 ? Math.min(540, root.hostItem.width - 48) : 540
    x: root.hostItem ? Math.round((root.hostItem.width - width) / 2) : 0
    y: root.hostItem ? Math.max(24, Math.round((root.hostItem.height - height) / 2)) : 24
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

    /** `ids` is one song's public ID or a list of them. */
    function openFor(ids, title) {
        root.songIds = Array.isArray(ids) ? ids : [String(ids || "")];
        root.songTitle = String(title || "");
        root.errorMessage = "";
        root.searchText = "";
        root.newName = "";
        root.busy = false;
        root.playlists = [];
        root.loadPlaylists();
        root.open();
    }

    function loadPlaylists() {
        const generation = ++root.generation;
        root.state = "loading";
        root.errorMessage = "";
        root.playlists = [];
        root.fetchPage(generation, 0, []);
    }

    function fetchPage(generation, offset, rows) {
        helper.get("/api/playlists/", { limit: 100, offset: offset }, function(response) {
            if (generation !== root.generation) return;
            if (!helper.ok(response)) {
                root.state = "error";
                root.errorMessage = helper.errorMessage(response, "Could not load playlists.");
                return;
            }
            const page = helper.arrayOf(helper.payload(response));
            const combined = rows.concat(page);
            const meta = helper.meta(response);
            const total = meta.total !== undefined ? Number(meta.total) : combined.length;
            if (page.length >= 100 && combined.length < total) {
                root.fetchPage(generation, combined.length, combined);
                return;
            }
            root.playlists = combined;
            root.state = "ready";
        });
    }

    /** Adds the songs in order, stops at the first refusal and calls back with the last answer. */
    function postSongs(playlistPublicId, index, done) {
        helper.post("/api/playlists/" + encodeURIComponent(playlistPublicId) + "/songs",
                    { songId: root.songIds[index] }, function(response) {
            if (helper.ok(response) && index + 1 < root.songIds.length) {
                root.postSongs(playlistPublicId, index + 1, done);
            } else {
                done(response);
            }
        });
    }

    function addToPlaylist(playlistPublicId, playlistName) {
        if (root.busy || String(playlistPublicId).length === 0) return;
        root.busy = true;
        root.errorMessage = "";
        root.postSongs(String(playlistPublicId), 0, function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "Failed to add song to playlist.");
                return;
            }
            root.added(String(playlistPublicId), String(playlistName || ""));
            root.close();
        });
    }

    function createAndAdd() {
        const name = root.newName.trim();
        if (name.length === 0) {
            root.errorMessage = "Playlist name is required.";
            return;
        }
        if (root.busy) return;
        root.busy = true;
        root.errorMessage = "";
        helper.post("/api/playlists/", {
            name: name,
            isPublic: false,
            isCollaborative: false,
            isSmart: false,
            smartRules: []
        }, function(response) {
            if (!helper.ok(response)) {
                root.busy = false;
                root.errorMessage = helper.errorMessage(response, "Failed to create playlist.");
                return;
            }
            const raw = response.data;
            const created = raw && typeof raw === "object" && raw.data !== undefined ? raw.data : raw;
            const id = created && created.publicId ? String(created.publicId) : "";
            if (id.length === 0) {
                root.busy = false;
                root.errorMessage = "The created playlist has no public id.";
                return;
            }
            root.postSongs(id, 0, function(addResponse) {
                root.busy = false;
                if (!helper.ok(addResponse)) {
                    root.errorMessage = helper.errorMessage(addResponse, "Playlist created, but the song could not be added.");
                    root.added(id, name);
                    return;
                }
                root.added(id, name);
                root.close();
            });
        });
    }

    MusicApi {
        id: helper
        api: root.api
    }

    contentItem: Column {
        width: 496
        spacing: 10

        DesktopText {
            width: parent.width
            text: "Add to Playlist"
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

                DesktopText {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: Math.min(400, parent.width)
                    text: root.errorMessage
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                    horizontalAlignment: Text.AlignHCenter
                }

                DesktopButton {
                    anchors.horizontalCenter: parent.horizontalCenter
                    text: "Retry"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.loadPlaylists()
                }
            }

            DesktopText {
                anchors.centerIn: parent
                visible: root.state === "ready" && root.filteredPlaylists.length === 0
                text: "No playlists yet. Create one below."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            ListView {
                id: playlistList
                anchors.fill: parent
                visible: root.state === "ready"
                clip: true
                spacing: 2
                model: root.filteredPlaylists
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: FocusScope {
                    readonly property string playlistId: String(modelData.publicId || "")
                    readonly property string playlistName: String(modelData.name || "")
                    width: playlistList.width
                    height: 38
                    activeFocusOnTab: true

                    Rectangle {
                        anchors.fill: parent
                        radius: DesktopTheme.radius.md
                        color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"
                        border.width: parent.activeFocus ? DesktopTheme.focus.ringWidth : 0
                        border.color: DesktopTheme.focus.ringColor
                    }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 10
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: playlistName + (modelData.songCount !== undefined ? "  ·  " + String(modelData.songCount) + " songs" : "")
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    MouseArea {
                        id: rowMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        enabled: !root.busy
                        cursorShape: Qt.PointingHandCursor
                        onClicked: root.addToPlaylist(playlistId, playlistName)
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
                onAccepted: root.createAndAdd()
            }

            DesktopButton {
                id: createButton
                objectName: "musicAddToPlaylistCreate"
                text: "Create"
                iconName: "plus"
                size: "sm"
                variant: "primary"
                enabled: !root.busy && root.newName.trim().length > 0
                onClicked: root.createAndAdd()
            }
        }

        DesktopText {
            id: errorText
            objectName: "musicAddToPlaylistError"
            width: parent.width
            visible: root.errorMessage.length > 0 && root.state !== "error"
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
                objectName: "musicAddToPlaylistCancel"
                text: "Close"
                variant: "ghost"
                onClicked: root.close()
            }
        }
    }
}
