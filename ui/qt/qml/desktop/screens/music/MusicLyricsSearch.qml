import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Searches LRCLIB for the lyrics of a song. `picked` carries the id of the result the user chose. */
Item {
    id: root
    objectName: "musicLyricsSearch"
    property var api: null
    /** The search “Auto” makes: the song's title and artist. */
    property string suggestion: ""
    /** A result is being applied; the results take no clicks meanwhile. */
    property bool applying: false

    property var results: []
    /** The last answered search. */
    property string answered: ""
    property bool failed: false
    property bool busy: false
    property int generation: 0

    readonly property string query: queryField.text.trim()

    signal picked(string resultId)

    function reset(suggestion) {
        ++root.generation;
        root.suggestion = suggestion;
        queryField.text = "";
        root.results = [];
        root.answered = "";
        root.failed = false;
        root.busy = false;
    }

    function search() {
        const query = root.query;
        if (query.length < 2) return;
        const generation = ++root.generation;
        root.busy = true;
        root.failed = false;
        helper.get("/api/lyrics/search", { q: query }, response => {
            if (generation !== root.generation) return;
            root.busy = false;
            root.failed = !helper.ok(response);
            root.results = root.failed ? [] : helper.arrayOf(helper.payload(response));
            root.answered = query;
        });
    }

    function describe(result) {
        const seconds = Math.round(Number(result.duration) || 0);
        return [result.artistName, result.albumName, seconds > 0 ? player.formatDuration(seconds) : "",
                result.instrumental ? "Instrumental" : ""].filter(part => part).join(" · ");
    }

    MusicApi { id: helper; api: root.api }
    MusicPlayer { id: player; api: root.api }

    Row {
        id: form
        width: parent.width
        spacing: 8

        DesktopTextField {
            id: queryField
            objectName: "musicLyricsQuery"
            width: Math.max(0, form.width - searchButton.width - autoButton.width - 2 * form.spacing)
            placeholderText: "Search lyrics…"
            onAccepted: root.search()
        }

        DesktopButton {
            id: searchButton
            objectName: "musicLyricsSearchButton"
            text: "Search"
            enabled: root.query.length >= 2
            onClicked: root.search()
        }

        DesktopButton {
            id: autoButton
            objectName: "musicLyricsAuto"
            text: "Auto"
            variant: "outline"
            onClicked: {
                queryField.text = root.suggestion;
                root.search();
            }
        }
    }

    DesktopSpinner {
        anchors.centerIn: parent
        visible: root.busy
        width: 22
        height: 22
    }

    DesktopText {
        objectName: "musicLyricsSearchHint"
        anchors.centerIn: parent
        width: Math.min(440, parent.width)
        visible: !root.busy && root.results.length === 0
        text: root.failed ? "The search failed. Try again."
            : root.answered.length > 0 ? "No results found for “" + root.answered + "”."
            : "Press “Auto” to search for “" + root.suggestion + "”."
        typeRole: DesktopTheme.text.bodySm
        color: root.failed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
        horizontalAlignment: Text.AlignHCenter
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    DesktopScrollArea {
        anchors.fill: parent
        anchors.topMargin: form.height + 10
        visible: !root.busy && root.results.length > 0

        Column {
            id: rows
            width: Math.max(0, parent.width - 12)
            spacing: 2

            Repeater {
                model: root.results
                delegate: DesktopListRow {
                    objectName: "musicLyricsResult-" + index
                    width: rows.width
                    enabled: !root.applying
                    opacity: enabled ? 1 : 0.5
                    title: String(modelData.trackName || "")
                    subtitle: root.describe(modelData)
                    detail: String(modelData.plainLyrics || "").replace(/\s+/g, " ").slice(0, 120)
                    onClicked: root.picked(String(modelData.id))
                }
            }
        }
    }
}
