import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Lyrics dialog for a song chosen from a library menu. Reads the cached lyrics and shows plain
 * or synced lines. An administrator can fetch missing lyrics from LRCLIB, or search it and apply a result.
 */
Popup {
    id: root
    objectName: "musicLyricsDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var controller: null
    property string songId: ""
    property string songTitle: ""
    property string artistName: ""
    property string state: "idle"
    property string errorMessage: ""
    property string plainLyrics: ""
    property string source: ""
    property bool instrumental: false
    property var lines: []
    /** The running request: `fetch`, `apply` or empty. */
    property string writing: ""
    property int generation: 0
    /** `lyrics` or `search`. */
    property string pane: "lyrics"
    property bool timestampsShown: true

    readonly property bool isAdmin: root.auth !== null && root.auth !== undefined && root.auth.isAdmin === true
    readonly property bool hasLyrics: root.lines.length > 0 || root.plainLyrics.trim().length > 0

    readonly property alias titleText: titleText
    readonly property alias contentColumn: contentColumn
    readonly property alias lyricsColumn: lyricsColumn
    readonly property alias plainText: plainText
    readonly property alias errorText: errorText
    readonly property alias fetchButton: fetchButton
    readonly property alias closeButton: closeButton

    readonly property int paneHeight: Math.max(120, Math.min(320, (root.parent ? root.parent.height : 600) - 240))
    readonly property var refusals: ({
        song_has_lyrics: "This song already has lyrics. They were left unchanged.",
        song_has_no_artist: "This song has no artist, which LRCLIB needs to look up its lyrics.",
        song_has_no_length: "This song has no length, which LRCLIB needs to look up its lyrics.",
        lrclib_rejected: "LRCLIB rejected the request."
    })

    // The menu that owns the dialog fills one row or card of a page.
    parent: Overlay.overlay
    anchors.centerIn: parent
    width: parent ? Math.min(620, parent.width - 48) : 620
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

    function openFor(song) {
        const data = song || ({});
        root.songId = String(data.publicId || "");
        root.songTitle = String(data.title || "Unknown");
        root.artistName = String(data.artistName || "");
        root.errorMessage = "";
        root.state = "loading";
        root.lines = [];
        root.plainLyrics = "";
        root.source = "";
        root.instrumental = false;
        root.writing = "";
        root.pane = "lyrics";
        searchPane.reset((root.songTitle + " " + root.artistName).trim());
        root.load();
        root.open();
    }

    function parseLrc(text) {
        const result = [];
        let offset = -0.15;
        const raw = String(text || "").split(/\r\n|\n|\r/);
        for (let i = 0; i < raw.length; ++i) {
            const line = raw[i].trim();
            if (line.length === 0) continue;
            const match = /^((?:\[[^\]]*\])+)(.*)$/.exec(line);
            if (!match) continue;
            const content = match[2].trim();
            const tags = match[1].match(/\[[^\]]*\]/g) || [];
            const stamps = [];
            for (let t = 0; t < tags.length; ++t) {
                const tag = tags[t].slice(1, -1).trim();
                const info = /^\s*offset\s*:(.*)$/i.exec(tag);
                if (info) {
                    const ms = parseFloat(info[1]);
                    if (isFinite(ms)) offset = ms / 1000;
                    continue;
                }
                const time = /^(\d+)\s*:\s*(\d+(?:\s*[.:]\s*\d+)?)\s*$/.exec(tag);
                if (time) {
                    const minutes = parseFloat(time[1]);
                    const seconds = parseFloat(time[2].replace(/\s+/g, "").replace(":", "."));
                    if (isFinite(minutes) && isFinite(seconds)) stamps.push(minutes * 60 + seconds);
                }
            }
            for (let s = 0; s < stamps.length; ++s) {
                result.push({ timestamp: Math.max(0, stamps[s] + offset), label: root.clock(stamps[s]), content: content });
            }
        }
        result.sort(function(a, b) { return a.timestamp - b.timestamp; });
        return result;
    }

    function clock(seconds) {
        return [seconds / 60, seconds % 60].map(part => String(Math.floor(part)).padStart(2, "0")).join(":");
    }

    function load() {
        root.state = "loading";
        root.errorMessage = "";
        if (!root.api || root.songId.length === 0) {
            ++root.generation;
            root.state = "error";
            root.errorMessage = "Lyrics are not available.";
            return;
        }
        root.read(null);
    }

    /** With `done`, the read keeps what is shown when it fails. */
    function read(done) {
        const generation = ++root.generation;
        root.api.get("/api/songs/" + encodeURIComponent(root.songId) + "/lyrics", function(response) {
            if (generation !== root.generation) {
                if (done) done(false);
                return;
            }
            const missing = response && response.status === 404;
            const failed = !missing && !helper.ok(response);
            if (failed && root.state !== "loading") {
                if (done) done(false);
                return;
            }
            const data = helper.ok(response) ? helper.payload(response) || {} : {};
            root.plainLyrics = String(data.plainLyrics || "");
            root.source = String(data.source || "");
            root.instrumental = data.isInstrumental === true;
            const lines = root.parseLrc(String(data.syncedLyrics || ""));
            if (liveReload.differs(root.lines, lines)) root.lines = lines;
            root.errorMessage = failed ? helper.errorMessage(response, "Could not load lyrics.") : "";
            root.state = failed ? "error" : (root.hasLyrics || root.instrumental ? "ready" : "empty");
            if (done) done(!failed);
        });
    }

    function fetchFromLrclib() {
        root.write("fetch", "/api/songs/" + encodeURIComponent(root.songId) + "/lyrics/fetch", {}, "Failed to fetch lyrics.");
    }

    function applyResult(resultId) {
        root.write("apply", "/api/lyrics/search/" + encodeURIComponent(resultId) + "/apply", { songPublicId: root.songId },
                   "Failed to apply lyrics.");
    }

    function write(action, path, body, fallback) {
        if (root.writing.length > 0 || !root.isAdmin) return;
        const songId = root.songId;
        root.writing = action;
        helper.post(path, body, response => {
            // The dialog may show another song by now, with a write of its own.
            const open = songId === root.songId;
            if (open) root.writing = "";
            if (!helper.ok(response)) {
                DesktopToasts.failure(Object.assign({}, response, { error: root.refusal(response) }), fallback);
                return;
            }
            const lyrics = helper.payload(response);
            if (Array.isArray(lyrics) && lyrics.length === 0) {
                DesktopToasts.show("No lyrics found on LRCLIB", "info");
                return;
            }
            DesktopToasts.success(action === "fetch" ? "Lyrics fetched" : "Lyrics applied");
            if (open) {
                root.pane = "lyrics";
                root.load();
            }
            const playing = root.controller ? root.controller.lyricsModel : null;
            if (playing && playing.songId === songId) playing.reload();
        });
    }

    function refusal(response) {
        if (response.status === 503) return "LRCLIB is unavailable. Try again later.";
        if (response.status !== 409) return response.error;
        return root.refusals[response.errorReason] || "The lyrics request could not be completed.";
    }

    MusicApi { id: helper; api: root.api }

    contentItem: Column {
        id: contentColumn
        spacing: 10
        width: root.width - root.leftPadding - root.rightPadding

        DesktopLiveReload {
            id: liveReload
            families: ["lyrics"]
            held: root.writing.length > 0 || root.songId.length === 0
            reload: done => root.read(done)
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopText {
                id: titleText
                width: Math.max(0, parent.width - closeButton.width - 8)
                text: "Lyrics — " + root.songTitle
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
            api: root.api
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

            DesktopText {
                id: errorText
                anchors.centerIn: parent
                width: Math.min(440, parent.width)
                visible: root.state === "error"
                text: root.errorMessage
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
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
                                text: (root.timestampsShown ? modelData.label + "  " : "") + modelData.content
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
                        text: root.plainLyrics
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
