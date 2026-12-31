import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * Quick search over artists, albums and songs, and over podcasts, audiobooks, books, magazines, newspapers and comics for a member
 * who has some. An artist or album opens in the context panel; a song plays with the other playable results as the queue; all else
 * opens its page.
 */
DesktopPopup {
    id: root
    accessibleName: "Search"
    property var client: null
    property var controller: null
    /** Whether the member has a library of magazines, newspapers or comics. */
    property bool offersReading: false
    /** Whether the member has a library of books. */
    property bool offersBooks: false
    /** Whether the member has a library of podcasts. */
    property bool offersPodcasts: false
    /** Whether the member has a library of audiobooks. */
    property bool offersAudiobooks: false

    signal navigateRequested(string path)

    /** Headings `{ heading, label }` and results `{ kind, item, label, meta, index }`, as listed. */
    property var rows: []
    /** The results are not those of the words in the field yet. The ones before them stay until then. */
    readonly property bool loading: root.query !== root.searched || searchRead.loading || podcastsRead.loading || audiobooksRead.loading || booksRead.loading || readingRead.loading
    /** The words that the core searches: the ones in the field as soon as the typing pauses. */
    property string searched: ""

    readonly property alias input: searchField
    readonly property string query: searchField.text.trim()
    readonly property string message: root.query.length === 0 ? "Start typing to search…"
        : root.loading ? ""
        : searchRead.errorMessage.length > 0 ? searchRead.errorMessage
        : podcastsRead.errorMessage.length > 0 ? podcastsRead.errorMessage
        : audiobooksRead.errorMessage.length > 0 ? audiobooksRead.errorMessage
        : booksRead.errorMessage.length > 0 ? booksRead.errorMessage
        : readingRead.errorMessage.length > 0 ? readingRead.errorMessage
        : root.rows.length > 0 ? "" : "No results for “" + root.query + "”."

    onLoadingChanged: {
        if (root.loading) return;
        root.showFound();
        list.currentIndex = root.rows.length > 0 ? 1 : -1;
        list.positionViewAtBeginning();
        if (root.query.length > 0) root.announceChosen();
    }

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
        if (root.query.length === 0) {
            typing.stop();
            root.searched = "";
        } else {
            typing.restart();
        }
    }

    Timer {
        id: typing
        interval: 200
        onTriggered: root.searched = root.query
    }

    function showFound() {
        const music = searchRead.value;
        const reading = readingRead.value;
        root.rows = [].concat(root.rowsOf("artist", "Artists", music), root.rowsOf("album", "Albums", music), root.rowsOf("song", "Songs", music),
                              root.podcastRows(podcastsRead.value),
                              root.rowsOf("audiobook", "Audiobooks", audiobooksRead.value, "books"), root.rowsOf("book", "Books", booksRead.value), root.rowsOf("title", "Titles", reading), root.rowsOf("issue", "Issues", reading));
    }

    /** `list` is the member of `found` that has them. */
    function rowsOf(kind, heading, found, list) {
        const items = found ? found[list || kind + "s"] : [];
        if (items.length === 0) return [];
        return [{ heading: true, label: heading }].concat(items.map((item, index) => ({
            kind: kind, item: item, index: index,
            label: String(kind === "issue" ? item.publication.title : item.title || item.name || "Untitled"),
            meta: root.metaOf(kind, item)
        })));
    }

    /** Shows and episodes under one heading. */
    function podcastRows(found) {
        const shows = root.rowsOf("show", "Podcasts", found);
        return shows.concat(root.rowsOf("episode", "Podcasts", found).slice(shows.length > 0 ? 1 : 0));
    }

    function metaOf(kind, item) {
        if (kind === "issue") return item.storyLine;
        if (kind === "book" || kind === "audiobook") return item.authorsText;
        if (kind === "show") return "Show";
        if (kind === "episode") return item.show.title;
        if (kind === "artist" || kind === "title") return "";
        return item.artistName + (item.available === false ? " · Unavailable" : "");
    }

    /** The focus stays in the field, so a reader hears the chosen result only this way. */
    function announceChosen() {
        const row = root.rows[list.currentIndex];
        const text = row ? [row.label, row.kind, row.meta].filter(part => part).join(", ") : root.message;
        if (text.length > 0) searchField.Accessible.announce(text);
    }

    function step(delta) {
        for (let next = list.currentIndex + delta; next >= 0 && next < root.rows.length; next += delta) {
            if (root.rows[next].heading) continue;
            list.currentIndex = next;
            // The heading above the first result scrolls into view with it.
            if (next === 1) list.positionViewAtBeginning();
            else list.positionViewAtIndex(next, ListView.Contain);
            root.announceChosen();
            return;
        }
    }

    /** The route of a result, for the kinds that open a page. */
    readonly property var pageOf: ({
        show: item => PodcastRoutes.show(item.publicId), episode: item => PodcastRoutes.episode(item.publicId),
        audiobook: item => AudiobookRoutes.book(item.publicId), book: item => BookRoutes.book(item.publicId),
        title: item => ReadingRoutes.title(item), issue: item => ReadingRoutes.issue(item.publicId)
    })

    function choose(index) {
        const row = root.rows[index];
        // While a search runs, the list still shows the results of the one before it.
        if (!row || row.heading || root.loading) return;
        if (row.kind === "song" && row.item.available !== false) {
            const songs = root.rows.filter(other => other.kind === "song").map(other => other.item);
            player.play({ kind: "songs", songs: songs, index: row.index, sourceId: "search", name: "Search" }, error => {
                if (error.length > 0) DesktopToasts.error(error);
                else root.close();
            });
        } else if (root.pageOf[row.kind]) {
            root.close();
            root.navigateRequested(root.pageOf[row.kind](row.item));
        } else {
            DesktopSelection.select(row.kind, String(row.item.publicId));
            root.close();
        }
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    contentItem: FocusScope {
        implicitHeight: column.implicitHeight + 24

        ClientRead {
            id: searchRead
            client: root.client
            name: root.searched.length > 0 ? "search.music" : ""
            parameters: ({ q: root.searched, artists: 5, albums: 8, songs: 8 })
            onChanged: if (!root.loading) root.showFound()
        }

        ClientRead {
            id: podcastsRead
            client: root.client
            name: root.offersPodcasts && root.searched.length > 0 ? "search.podcasts" : ""
            parameters: ({ q: root.searched, shows: 3, episodes: 5, dates: SystemDates.words })
            onChanged: if (!root.loading) root.showFound()
        }

        ClientRead {
            id: booksRead
            client: root.client
            name: root.offersBooks && root.searched.length > 0 ? "search.books" : ""
            parameters: ({ q: root.searched, books: 5, authors: 1, series: 1 })
            onChanged: if (!root.loading) root.showFound()
        }

        ClientRead {
            id: audiobooksRead
            client: root.client
            name: root.offersAudiobooks && root.searched.length > 0 ? "search.audiobooks" : ""
            parameters: ({ q: root.searched, books: 5, authors: 1, series: 1 })
            onChanged: if (!root.loading) root.showFound()
        }

        ClientRead {
            id: readingRead
            client: root.client
            name: root.offersReading && root.searched.length > 0 ? "search.reading" : ""
            parameters: ({ q: root.searched, titles: 5, issues: 5, dates: SystemDates.words })
            onChanged: if (!root.loading) root.showFound()
        }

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
                placeholderText: ["Search albums", "artists", "songs"].concat(root.offersPodcasts ? ["podcasts"] : [], root.offersAudiobooks ? ["audiobooks"] : [], root.offersReading ? ["magazines", "comics"] : [], root.offersBooks ? ["books"] : []).join(", ") + "…"
                onAccepted: root.choose(list.currentIndex)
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
                    readonly property bool chosen: !heading && ListView.isCurrentItem
                    objectName: "spotlightRow-" + index
                    Accessible.role: heading ? Accessible.Heading : Accessible.ListItem
                    Accessible.name: [row.label, row.meta].filter(part => part).join(", ")
                    Accessible.selectable: !heading
                    Accessible.selected: chosen
                    Accessible.onPressAction: root.choose(index)
                    width: ListView.view ? ListView.view.width : 200
                    height: DesktopTheme.scaled(heading ? 28 : 34)
                    radius: DesktopTheme.radius.md
                    color: chosen ? DesktopTheme.color.selected : "transparent"

                    // The focus stays in the search field, whose Return opens this row.
                    DesktopFocusRing {
                        controlRadius: result.radius
                        inset: true
                        visible: result.chosen && DesktopKeys.keyboard
                    }

                    DesktopText {
                        anchors.left: parent.left
                        anchors.leftMargin: 10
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
                        color: result.chosen ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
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
