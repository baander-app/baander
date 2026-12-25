import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Searches the song catalog and adds the chosen song to a playlist. */
DesktopPopup {
    id: root
    accessibleName: "Add a song"
    objectName: "musicPlaylistAddSongDialog"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string playlistPublicId: ""
    property string query: ""
    /** What was searched for, or empty before the first search. */
    property string searched: ""
    /** Why the song was not added. */
    property string actionError: ""

    readonly property alias songs: songsRead.rows
    readonly property alias busy: actions.busy
    readonly property string errorMessage: root.actionError || songsRead.errorMessage
    readonly property string state: songsRead.loading ? "loading"
        : (songsRead.errorMessage.length > 0 ? "error" : (root.songs.length === 0 ? "empty" : "ready"))

    readonly property alias searchField: searchField
    readonly property alias songsList: songsList
    readonly property alias errorText: errorText
    readonly property alias spinner: spinner

    signal added(string message)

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
        root.searched = "";
        root.actionError = "";
        root.open();
    }

    function search() {
        root.actionError = "";
        const term = root.query.trim();
        if (term.length > 0 && term === root.searched) songsRead.retry();
        root.searched = term;
    }

    function addSong(song) {
        if (actions.busy || !song.publicId) return;
        root.actionError = "";
        actions.call("playlists.addSongs", { publicId: root.playlistPublicId, songIds: [song.publicId] }, answer => {
            if (!answer.ok) {
                root.actionError = answer.error;
                return;
            }
            root.added(answer.value.message);
            root.close();
        });
    }

    ClientActions { id: actions; client: root.client }

    contentItem: Column {
        width: 560
        spacing: 10

        ClientRead {
            id: songsRead
            client: root.client
            name: root.searched.length > 0 ? "library.songs" : ""
            parameters: ({ q: root.searched, limit: 25, sort: "title", order: "asc" })
        }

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
                    text: songsRead.errorMessage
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
                text: root.searched.length === 0 ? "Search for a song to add." : "No songs found."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            FocusReveal { view: songsList }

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
                    height: DesktopTheme.scaled(46)
                    activeFocusOnTab: true

                    function choose() {
                        if (!actions.busy) root.addSong(song);
                    }

                    Accessible.role: Accessible.ListItem
                    Accessible.name: songText.text
                    Accessible.onPressAction: choose()

                    Keys.onPressed: event => {
                        if (!DesktopKeys.activates(event)) return;
                        choose();
                        event.accepted = true;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: DesktopTheme.radius.md
                        color: rowMouse.containsMouse ? DesktopTheme.color.hover : "transparent"
                        border.width: parent.activeFocus ? DesktopTheme.focus.ringWidth : 0
                        border.color: DesktopTheme.focus.ringColor
                    }

                    DesktopText {
                        id: songText
                        anchors.left: parent.left
                        anchors.leftMargin: 10
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: String(song.title || "Unknown") +
                              (song.artistName ? "  ·  " + String(song.artistName) : "") +
                              (song.albumName ? "  ·  " + String(song.albumName) : "")
                        typeRole: DesktopTheme.text.bodySm
                        color: song.available !== false ? DesktopTheme.color.foreground
                            : (rowMouse.containsMouse ? DesktopTheme.color.stateMutedForeground
                                : DesktopTheme.color.mutedForeground)
                        elide: Text.ElideRight
                    }

                    MouseArea {
                        id: rowMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        enabled: !actions.busy
                        cursorShape: Qt.PointingHandCursor
                        onClicked: {
                            parent.forceActiveFocus();
                            choose();
                        }
                    }
                }
            }
        }

        DesktopText {
            id: errorText
            objectName: "musicPlaylistAddSongError"
            width: parent.width
            visible: root.actionError.length > 0
            text: root.actionError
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
