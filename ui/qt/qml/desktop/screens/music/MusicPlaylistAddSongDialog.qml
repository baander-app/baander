import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Searches the song catalog and adds the chosen song to a playlist. */
Popup {
    id: root
    objectName: "musicPlaylistAddSongDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string playlistPublicId: ""
    property string query: ""
    property var songs: []
    property string state: "ready"
    property string errorMessage: ""
    property bool busy: false
    property int generation: 0

    readonly property alias searchField: searchField
    readonly property alias songsList: songsList
    readonly property alias errorText: errorText
    readonly property alias spinner: spinner

    signal songAdded(string songPublicId)

    width: parent && parent.width > 0 ? Math.min(600, parent.width - 48) : 600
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

    function openFor(playlistPublicId) {
        root.playlistPublicId = String(playlistPublicId || "");
        root.query = "";
        root.songs = [];
        root.errorMessage = "";
        root.state = "ready";
        root.busy = false;
        root.open();
    }

    function search() {
        const generation = ++root.generation;
        const term = root.query.trim();
        if (term.length === 0) {
            root.songs = [];
            root.state = "empty";
            root.errorMessage = "";
            return;
        }
        root.state = "loading";
        root.errorMessage = "";
        root.songs = [];
        helper.get("/api/songs/", { q: term, limit: 25, sort: "title", order: "asc" }, function(response) {
            if (generation !== root.generation) return;
            if (!helper.ok(response)) {
                root.state = "error";
                root.errorMessage = helper.errorMessage(response, "Could not search songs.");
                return;
            }
            root.songs = helper.arrayOf(helper.payload(response));
            root.state = root.songs.length === 0 ? "empty" : "ready";
        });
    }

    function addSong(song) {
        if (root.busy || !song || !song.publicId) return;
        root.busy = true;
        root.errorMessage = "";
        helper.post("/api/playlists/" + encodeURIComponent(root.playlistPublicId) + "/songs",
                    { songId: String(song.publicId) }, function(response) {
            root.busy = false;
            if (!helper.ok(response)) {
                root.errorMessage = helper.errorMessage(response, "The song could not be added.");
                return;
            }
            root.songAdded(String(song.publicId));
            root.close();
        });
    }

    MusicApi {
        id: helper
        api: root.api
    }

    contentItem: Column {
        width: 560
        spacing: 10

        DesktopText {
            width: parent.width
            text: "Add a song"
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.popoverForeground
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopTextField {
                id: searchField
                objectName: "musicPlaylistAddSongSearch"
                width: Math.max(120, parent.width - searchButton.width - 8)
                placeholderText: "Search songs..."
                text: root.query
                onTextChanged: root.query = text
                onAccepted: root.search()
            }

            DesktopButton {
                id: searchButton
                objectName: "musicPlaylistAddSongSearchButton"
                text: "Search"
                iconName: "search"
                size: "sm"
                variant: "secondary"
                onClicked: root.search()
            }
        }

        Item {
            width: parent.width
            height: 264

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
                    width: Math.min(420, parent.width)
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
                    onClicked: root.search()
                }
            }

            DesktopText {
                anchors.centerIn: parent
                visible: root.state === "empty"
                text: root.query.trim().length === 0 ? "Search for a song to add." : "No songs found."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            ListView {
                id: songsList
                objectName: "musicPlaylistAddSongList"
                anchors.fill: parent
                visible: root.state === "ready"
                clip: true
                spacing: 2
                model: root.songs
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: FocusScope {
                    readonly property var song: modelData || ({})
                    width: songsList.width
                    height: 46
                    activeFocusOnTab: true

                    Rectangle {
                        anchors.fill: parent
                        radius: DesktopTheme.radius.md
                        color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"
                    }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 10
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: String(song.title || "Unknown") +
                              (song.artistName ? "  ·  " + String(song.artistName) : "") +
                              (song.albumName ? "  ·  " + String(song.albumName) : "")
                        typeRole: DesktopTheme.text.bodySm
                        color: song.available === false ? DesktopTheme.color.mutedForeground : DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    MouseArea {
                        id: rowMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        enabled: !root.busy
                        cursorShape: Qt.PointingHandCursor
                        onClicked: {
                            rowMouseFocus.forceActiveFocus();
                            root.addSong(song);
                        }
                    }

                    FocusScope {
                        id: rowMouseFocus
                        anchors.fill: parent
                        visible: false
                    }
                }
            }
        }

        DesktopText {
            id: errorText
            objectName: "musicPlaylistAddSongError"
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
                objectName: "musicPlaylistAddSongClose"
                text: "Close"
                variant: "ghost"
                onClicked: root.close()
            }
        }
    }
}
