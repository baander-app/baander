import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Lyrics dialog for a song chosen from a library menu. Reads the cached lyrics and shows plain
 * or synced lines. An administrator can fetch missing lyrics from LRCLIB, or search it and apply a result.
 */
DesktopPopup {
    id: root
    accessibleName: "Lyrics of " + root.songTitle
    objectName: "musicLyricsDialog"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var controller: null
    property string songId: ""
    property string songTitle: ""
    property string artistName: ""
    /** The running request: `fetch`, `apply` or empty. */
    property string writing: ""
    /** `lyrics` or `search`. */
    property string pane: "lyrics"
    property bool timestampsShown: true

    readonly property var lyrics: lyricsRead.value || ({})
    readonly property var lines: root.lyrics.lines || []
    readonly property string source: String(root.lyrics.source || "")
    readonly property bool hasLyrics: root.lyrics.hasText === true
    readonly property bool instrumental: root.lyrics.isInstrumental === true
    readonly property string errorMessage: lyricsRead.notFound ? "" : lyricsRead.errorMessage
    readonly property string state: {
        if (lyricsRead.loading) return "loading";
        if (root.errorMessage.length > 0) return "error";
        return root.hasLyrics || root.instrumental ? "ready" : "empty";
    }
    readonly property bool isAdmin: root.auth !== null && root.auth !== undefined && root.auth.isAdmin === true

    readonly property alias titleText: titleText
    readonly property alias contentColumn: contentColumn
    readonly property alias lyricsColumn: lyricsColumn
    readonly property alias plainText: plainText
    readonly property alias errorText: errorText
    readonly property alias fetchButton: fetchButton
    readonly property alias closeButton: closeButton

    readonly property int paneHeight: Math.max(120, Math.min(320, (root.parent ? root.parent.height : 600) - 240))

    // The menu that owns the dialog fills one row or card of a page.
    parent: Overlay.overlay
    anchors.centerIn: parent
    width: parent ? Math.min(620, parent.width - 48) : 620
    padding: 20
    modal: true
    focus: true
    closePolicy: Popup.CloseOnEscape

    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    function openFor(song) {
        const data = song || ({});
        root.songId = String(data.publicId || "");
        root.songTitle = String(data.title || "Unknown");
        root.artistName = String(data.artistName || "");
        root.writing = "";
        root.pane = "lyrics";
        searchPane.reset((root.songTitle + " " + root.artistName).trim());
        root.open();
    }

    function fetchFromLrclib() {
        root.write("fetch", "lyrics.fetch", { publicId: root.songId });
    }

    function applyResult(resultId) {
        root.write("apply", "lyrics.apply", { resultId: resultId, songPublicId: root.songId });
    }

    function write(action, name, parameters) {
        if (root.writing.length > 0 || !root.isAdmin) return;
        const songId = root.songId;
        root.writing = action;
        writes.call(name, parameters, answer => {
            // The dialog may show another song by now, with a write of its own.
            const open = songId === root.songId;
            if (open) root.writing = "";
            if (!answer.ok) {
                DesktopToasts.error(answer.error);
                return;
            }
            DesktopToasts.show(answer.value.message, answer.value.found ? "success" : "info");
            if (!answer.value.found) return;
            if (open) root.pane = "lyrics";
            const playing = root.controller ? root.controller.lyricsModel : null;
            if (playing && playing.songId === songId) playing.reload();
        });
    }

    ClientActions { id: writes; client: root.client }

    contentItem: Column {
        id: contentColumn
        spacing: 10
        width: root.width - root.leftPadding - root.rightPadding

        ClientRead {
            id: lyricsRead
            client: root.client
            active: root.visible
            name: root.songId.length > 0 ? "lyrics.song" : ""
            parameters: ({ publicId: root.songId })
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopText {
                id: titleText
                width: Math.max(0, parent.width - closeButton.width - 8)
                text: "Lyrics — " + root.songTitle
                heading: true
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.popoverForeground
                elide: Text.ElideRight
            }

            DesktopButton {
                id: closeButton
                objectName: "musicLyricsClose"
                text: "Close"
                size: "sm"
                variant: "ghost"
                onClicked: root.close()
            }
        }

        DesktopText {
            visible: root.artistName.length > 0
            width: parent.width
            text: root.artistName
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        DesktopTabs {
            id: tabs
            objectName: "musicLyricsTabs"
            width: parent.width
            visible: root.isAdmin
            model: [{ key: "lyrics", label: "Lyrics", icon: "lyrics" }, { key: "search", label: "Search", icon: "search" }]
            onTabSelected: key => root.pane = key

            // select() assigns `currentKey`, which would end a plain binding.
            Binding {
                target: tabs
                property: "currentKey"
                value: root.pane
            }
        }

        MusicLyricsSearch {
            id: searchPane
            width: parent.width
            height: root.paneHeight
            visible: root.pane === "search"
            client: root.client
            applying: root.writing === "apply"
            onPicked: resultId => root.applyResult(resultId)
        }

        Item {
            width: parent.width
            height: root.paneHeight
            visible: root.pane === "lyrics"

            DesktopSpinner {
                anchors.centerIn: parent
                visible: root.state === "loading"
                width: 22
                height: 22
            }

            DesktopErrorText {
                id: errorText
                anchors.centerIn: parent
                width: Math.min(440, parent.width)
                visible: root.state === "error"
                text: root.errorMessage
                horizontalAlignment: Text.AlignHCenter
            }

            DesktopText {
                anchors.centerIn: parent
                width: Math.min(440, parent.width)
                visible: root.state !== "loading" && root.state !== "error" && !root.hasLyrics
                text: root.instrumental ? "This track is instrumental." : "No lyrics available."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopScrollArea {
                id: lyricsScroll
                anchors.fill: parent
                visible: root.state !== "loading" && root.state !== "error" && root.hasLyrics
                readable: true
                Accessible.role: Accessible.StaticText
                Accessible.name: root.lines.length > 0 ? root.lines.map(line => line.content).join("\n") : plainText.text

                DesktopFocusRing {
                    parent: lyricsScroll
                    control: lyricsScroll
                    inset: true
                }

                Column {
                    width: Math.max(0, parent.width - 16)
                    spacing: 6

                    Column {
                        id: lyricsColumn
                        width: parent.width
                        spacing: 6
                        visible: root.lines.length > 0

                        Repeater {
                            model: root.lines
                            delegate: DesktopText {
                                width: lyricsColumn.width
                                text: (root.timestampsShown ? modelData.timeText + "  " : "") + modelData.content
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                horizontalAlignment: Text.AlignHCenter
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }
                    }

                    DesktopText {
                        id: plainText
                        width: parent.width
                        visible: root.lines.length === 0
                        text: String(root.lyrics.plainLyrics || "")
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }
        }

        Item {
            width: parent.width
            height: actions.height
            visible: root.pane === "lyrics"

            DesktopText {
                anchors.left: parent.left
                anchors.right: actions.left
                anchors.rightMargin: 8
                anchors.verticalCenter: parent.verticalCenter
                visible: root.source.length > 0
                text: "Source: " + root.source
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            Row {
                id: actions
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    objectName: "musicLyricsTimestamps"
                    visible: root.lines.length > 0
                    text: root.timestampsShown ? "Hide timestamps" : "Show timestamps"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.timestampsShown = !root.timestampsShown
                }

                DesktopButton {
                    id: fetchButton
                    objectName: "musicLyricsFetch"
                    visible: root.isAdmin
                    text: root.writing === "fetch" ? "Fetching…" : "Fetch from LRCLIB"
                    size: "sm"
                    variant: "secondary"
                    enabled: root.writing.length === 0 && root.songId.length > 0
                    onClicked: root.fetchFromLrclib()
                }
            }
        }
    }
}
