import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * Quick search over artists, albums and songs. An artist or album opens in the context panel; a
 * song plays with the other playable results as the queue.
 */
Popup {
    id: root
    property var api: null
    property var controller: null

    /** Headings `{ heading, label }` and results `{ kind, item, label, meta, index }`, as listed. */
    property var rows: []
    property bool loading: false
    property string errorMessage: ""
    property int serial: 0

    readonly property alias input: searchField
    readonly property string query: searchField.text.trim()
    readonly property string message: root.query.length === 0 ? "Start typing to search…"
        : root.loading ? ""
        : root.errorMessage.length > 0 ? root.errorMessage
        : root.rows.length > 0 ? "" : "No results for “" + root.query + "”."

    modal: true
    focus: true
    padding: 0
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
    width: parent ? Math.min(560, parent.width - 48) : 560
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.round(parent.height * 0.16) : 0
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    onAboutToShow: searchField.text = ""
    onOpened: searchField.focusInput()
    onQueryChanged: {
        // Answers still on their way belong to a query that is no longer wanted.
        ++root.serial;
        root.loading = root.query.length > 0;
        if (root.query.length === 0) {
            typing.stop();
            root.rows = [];
        } else {
            typing.restart();
        }
    }

    Timer {
        id: typing
        interval: 200
        onTriggered: root.search()
    }

    function search() {
        const serial = ++root.serial;
        const query = root.query;
        const answers = {};
        let pending = 3;
        const read = (kind, limit) => helper.get("/api/" + kind + "s/", { q: query, limit: limit }, response => {
            if (serial !== root.serial) return;
            answers[kind] = response;
            if (--pending > 0) return;
            const failed = Object.values(answers).find(answer => !helper.ok(answer));
            root.errorMessage = failed ? helper.errorMessage(failed, "The search did not work. Try again.") : "";
            root.rows = root.rowsOf("artist", "Artists", answers.artist)
                .concat(root.rowsOf("album", "Albums", answers.album), root.rowsOf("song", "Songs", answers.song));
            root.loading = false;
            list.currentIndex = root.rows.length > 0 ? 1 : -1;
            list.positionViewAtBeginning();
        });
        read("album", 8);
        read("artist", 5);
        read("song", 8);
    }

    function rowsOf(kind, heading, response) {
        const items = helper.arrayOf(helper.payload(response));
        if (items.length === 0) return [];
        return [{ heading: true, label: heading }].concat(items.map((item, index) => ({
            kind: kind, item: item, index: index,
            label: String(item.title || item.name || "Untitled"),
            meta: kind === "album" ? helper.arrayOf(item.artists).map(artist => String(artist.name || "")).join(", ")
                : kind === "song" ? String(item.artistName || "") + (item.available === true ? "" : " · Unavailable") : ""
        })));
    }

    function step(delta) {
        for (let next = list.currentIndex + delta; next >= 0 && next < root.rows.length; next += delta) {
            if (root.rows[next].heading) continue;
            list.currentIndex = next;
            // The heading above the first result scrolls into view with it.
            if (next === 1) list.positionViewAtBeginning();
            else list.positionViewAtIndex(next, ListView.Contain);
            return;
        }
    }

    function choose(index) {
        const row = root.rows[index];
        // While a search runs, the list still shows the results of the one before it.
        if (!row || row.heading || root.loading) return;
        if (row.kind === "song" && row.item.available === true) {
            const songs = root.rows.filter(other => other.kind === "song").map(other => other.item);
            if (!player.playSongFromList("search", "Search", songs, row.index, {})) {
                DesktopToasts.error(player.lastError);
                return;
            }
        } else {
            DesktopSelection.select(row.kind, String(row.item.publicId));
        }
        root.close();
    }

    MusicApi { id: helper; api: root.api }
    MusicPlayer { id: player; controller: root.controller; api: root.api }

    contentItem: FocusScope {
        implicitHeight: column.implicitHeight + 24

        // A modal popup blocks the shell's own Ctrl+K.
        Shortcut {
            sequence: "Ctrl+K"
            enabled: root.opened
            onActivated: root.close()
        }

        Keys.onUpPressed: root.step(-1)
        Keys.onDownPressed: root.step(1)

        Column {
            id: column
            x: 12
            y: 12
            width: parent.width - 24
            spacing: 8

            DesktopTextField {
                id: searchField
                objectName: "desktopSpotlightInput"
                width: parent.width
                leadingIconName: "search"
                placeholderText: "Search albums, artists, songs…"
                onAccepted: root.choose(list.currentIndex)
                onEscapePressed: root.close()
            }

            DesktopText {
                objectName: "desktopSpotlightMessage"
                visible: root.message.length > 0
                width: parent.width
                topPadding: 12
                bottomPadding: 16
                text: root.message
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopSpinner {
                visible: root.loading && root.rows.length === 0
                anchors.horizontalCenter: parent.horizontalCenter
                width: 20
                height: 20
            }

            ListView {
                id: list
                objectName: "desktopSpotlightList"
                visible: root.rows.length > 0
                width: parent.width
                height: Math.min(contentHeight, 360)
                clip: true
                model: root.rows
                boundsBehavior: Flickable.StopAtBounds
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: Rectangle {
                    id: result
                    readonly property var row: modelData
                    readonly property bool heading: row.heading === true
                    objectName: "spotlightRow-" + index
                    width: ListView.view ? ListView.view.width : 200
                    height: heading ? 28 : 34
                    radius: DesktopTheme.radius.md
                    color: !heading && ListView.isCurrentItem ? DesktopTheme.color.highlight : "transparent"

                    DesktopIcon {
                        id: resultIcon
                        x: 10
                        anchors.verticalCenter: parent.verticalCenter
                        visible: !result.heading
                        name: result.heading ? "" : result.row.kind + "s"
                        size: 14
                        tone: "muted"
                    }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: result.heading ? 10 : 34
                        anchors.right: resultMeta.left
                        anchors.rightMargin: 12
                        anchors.verticalCenter: parent.verticalCenter
                        text: result.heading ? result.row.label.toUpperCase() : result.row.label
                        typeRole: result.heading ? DesktopTheme.text.label : DesktopTheme.text.bodySm
                        color: result.heading ? DesktopTheme.color.mutedForeground : DesktopTheme.color.popoverForeground
                    }

                    DesktopText {
                        id: resultMeta
                        anchors.right: parent.right
                        anchors.rightMargin: 12
                        anchors.verticalCenter: parent.verticalCenter
                        width: Math.min(implicitWidth, result.width * 0.4)
                        text: result.row.meta || ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    MouseArea {
                        anchors.fill: parent
                        enabled: !result.heading
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onPositionChanged: list.currentIndex = index
                        onClicked: root.choose(index)
                    }
                }
            }
        }
    }
}
