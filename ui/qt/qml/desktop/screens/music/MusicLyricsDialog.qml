import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Lyrics dialog for a song chosen from a library menu. Reads the cached lyrics, shows plain
 * or synced lines, and lets an administrator fetch from LRCLIB and reload them.
 */
Popup {
    id: root
    objectName: "musicLyricsDialog"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var host: null
    property string songId: ""
    property string songTitle: ""
    property string artistName: ""
    property string state: "idle"
    property string errorMessage: ""
    property string plainLyrics: ""
    property string source: ""
    property bool instrumental: false
    property var lines: []
    property bool fetchBusy: false
    property int generation: 0

    readonly property bool isAdmin: root.auth !== null && root.auth !== undefined && root.auth.isAdmin === true
    readonly property bool hasLyrics: root.lines.length > 0 || root.plainLyrics.trim().length > 0

    readonly property alias titleText: titleText
    readonly property alias contentColumn: contentColumn
    readonly property alias lyricsColumn: lyricsColumn
    readonly property alias plainText: plainText
    readonly property alias errorText: errorText
    readonly property alias fetchButton: fetchButton
    readonly property alias closeButton: closeButton

    width: root.host && root.host.width > 0 ? Math.min(620, root.host.width - 48) : 620
    height: Math.min(560, Math.max(260, contentColumn.implicitHeight + 40))
    x: root.host ? Math.round((root.host.width - width) / 2) : 0
    y: root.host ? Math.max(24, Math.round((root.host.height - height) / 2)) : 24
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
        root.fetchBusy = false;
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
                result.push({ timestamp: Math.max(0, stamps[s] + offset), content: content });
            }
        }
        result.sort(function(a, b) { return a.timestamp - b.timestamp; });
        return result;
    }

    function load() {
        const generation = ++root.generation;
        root.state = "loading";
        root.errorMessage = "";
        if (!root.api || root.songId.length === 0) {
            root.state = "error";
            root.errorMessage = "Lyrics are not available.";
            return;
        }
        root.api.get("/api/songs/" + encodeURIComponent(root.songId) + "/lyrics", function(response) {
            if (generation !== root.generation) return;
            if (!response || response.ok !== true) {
                if (response && response.status === 404) {
                    root.state = "empty";
                    return;
                }
                root.state = "error";
                root.errorMessage = response && response.error
                    ? String(response.error) : "Could not load lyrics.";
                return;
            }
            const body = response.data && response.data.data !== undefined ? response.data.data : response.data;
            const data = body && typeof body === "object" ? body : {};
            root.plainLyrics = String(data.plainLyrics || "");
            root.source = String(data.source || "");
            root.instrumental = data.isInstrumental === true;
            root.lines = root.parseLrc(String(data.syncedLyrics || ""));
            root.state = (root.hasLyrics || root.instrumental) ? "ready" : "empty";
        });
    }

    function fetchFromLrclib() {
        if (root.fetchBusy || !root.api || !root.isAdmin || root.songId.length === 0) return;
        root.fetchBusy = true;
        root.errorMessage = "";
        root.api.post("/api/songs/" + encodeURIComponent(root.songId) + "/lyrics/fetch", {}, function(response) {
            root.fetchBusy = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error
                    ? String(response.error) : "Failed to fetch lyrics.";
                return;
            }
            root.load();
        });
    }

    contentItem: Column {
        id: contentColumn
        spacing: 10
        width: root.width - root.leftPadding - root.rightPadding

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

        Item {
            width: parent.width
            height: 320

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
                                width: parent.width
                                text: modelData && modelData.content !== undefined
                                    ? String(modelData.content) : ""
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

        Row {
            width: parent.width
            spacing: 8

            DesktopText {
                width: Math.max(0, parent.width - fetchButton.width - 8)
                anchors.verticalCenter: parent.verticalCenter
                visible: root.source.length > 0
                text: "Source: " + root.source
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            DesktopButton {
                id: fetchButton
                objectName: "musicLyricsFetch"
                visible: root.isAdmin
                text: root.fetchBusy ? "Fetching…" : "Fetch from LRCLIB"
                size: "sm"
                variant: "secondary"
                enabled: !root.fetchBusy && root.songId.length > 0
                onClicked: root.fetchFromLrclib()
            }
        }
    }
}
