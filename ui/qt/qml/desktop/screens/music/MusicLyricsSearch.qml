import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Searches LRCLIB for the lyrics of a song. `picked` carries the id of the result the user chose. */
Item {
    id: root
    objectName: "musicLyricsSearch"
    property var client: null
    /** The search “Auto” makes: the song's title and artist. */
    property string suggestion: ""
    /** A result is being applied; the results take no clicks meanwhile. */
    property bool applying: false

    property var results: []
    /** The last answered search. */
    property string answered: ""
    /** Why the last search failed. */
    property string errorMessage: ""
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
        root.errorMessage = "";
        root.busy = false;
    }

    function search() {
        const query = root.query;
        if (!searchButton.enabled) return;
        const generation = ++root.generation;
        root.busy = true;
        root.errorMessage = "";
        actions.call("lyrics.search", { q: query }, answer => {
            if (generation !== root.generation) return;
            root.busy = false;
            root.errorMessage = answer.error;
            root.results = answer.ok ? answer.value.rows : [];
            root.answered = query;
        });
    }

    ClientActions { id: actions; client: root.client }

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
        text: root.errorMessage.length > 0 ? root.errorMessage
            : root.answered.length > 0 ? "No results found for “" + root.answered + "”."
            : "Press “Auto” to search for “" + root.suggestion + "”."
        typeRole: DesktopTheme.text.bodySm
        color: root.errorMessage.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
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

            ArrowGroup {}

            Repeater {
                model: root.results
                delegate: DesktopListRow {
                    objectName: "musicLyricsResult-" + index
                    width: rows.width
                    enabled: !root.applying
                    opacity: enabled ? 1 : 0.5
                    title: String(modelData.trackName || "")
                    subtitle: modelData.detailText
                    detail: modelData.excerpt
                    onClicked: root.picked(String(modelData.id))
                }
            }
        }
    }
}
