import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Matches an album, song or artist with MusicBrainz: the candidates of a search, then the comparison with the one that
 * was picked, whose ticked rows an apply writes.
 */
DesktopDialog {
    id: root
    objectName: "musicBrainzMatchDialog"
    title: "Match with MusicBrainz"
    message: ({ album: "Album", song: "Song", artist: "Artist" })[root.itemType] + " “" + root.itemTitle + "”"
    width: parent && parent.width > 0 ? Math.min(root.inComparison ? 860 : 560, Math.max(0, parent.width - 48)) : 560
    confirmText: "Close"
    showCancel: false
    danger: false
    // Return searches.
    returnAccepts: false

    property var client: null
    property string itemType: "album"
    property string publicId: ""
    property string itemTitle: ""
    property string itemArtist: ""

    property string searchTitle: ""
    property string searchArtist: ""

    /** The state `musicMatch` of the client core, which has one match at a time. */
    readonly property var match: matchWatch.state || ({ title: "", artist: "", searching: false, searchError: "", candidates: null,
        nothingFound: "", candidate: "", comparing: false, comparisonError: "", compared: false, notice: "", ticks: {},
        artistActions: [], applying: false, applyError: "", stale: false })
    readonly property var candidateEntries: root.match.candidates || []
    readonly property bool candidatesLoading: root.match.searching
    readonly property string candidatesError: root.match.searchError
    readonly property bool comparisonLoading: root.match.comparing
    readonly property string comparisonError: root.match.comparisonError
    readonly property bool compared: root.match.compared
    /** The item has changed since the comparison. */
    readonly property bool comparisonStale: root.match.stale
    readonly property bool applying: root.match.applying
    readonly property string applyError: root.match.applyError
    readonly property bool inComparison: root.match.candidate.length > 0
    readonly property var ticks: root.match.ticks
    readonly property var artistActions: root.match.artistActions

    // The server answers a search with the title and artist that it has used.
    readonly property string usedTitle: root.match.title
    readonly property string usedArtist: root.match.artist
    onUsedTitleChanged: root.searchTitle = root.usedTitle
    onUsedArtistChanged: root.searchArtist = root.usedArtist

    signal applied(var result)

    ClientActions { id: actions; client: root.client }
    ClientWatch { id: matchWatch; client: root.client; name: "musicMatch" }
    ClientWatch { id: rowsWatch; client: root.client; name: "musicMatch.rows" }

    function openWith(type, id, titleText, artistText) {
        root.itemType = String(type || "album");
        root.publicId = String(id || "");
        root.itemTitle = String(titleText || "");
        root.itemArtist = String(artistText || "");
        root.searchTitle = root.itemTitle;
        root.searchArtist = root.itemType === "artist" ? "" : root.itemArtist;
        root.open();
        actions.call("musicMatch.open", { itemType: root.itemType, publicId: root.publicId, title: root.itemTitle, artist: root.itemArtist });
    }

    function loadCandidates() {
        actions.call("musicMatch.search", { title: root.searchTitle, artist: root.searchArtist });
    }

    function search() {
        if (!root.candidatesLoading && root.searchTitle.trim().length > 0) root.loadCandidates();
    }

    function pickCandidate(candidateId) { actions.call("musicMatch.pick", { candidate: candidateId }); }
    function loadComparison() { actions.call("musicMatch.compare"); }
    function backToCandidates() { actions.call("musicMatch.back"); }
    function setTick(key, checked) { actions.call("musicMatch.tick", { key: key, on: checked }); }

    function applyMatch() {
        const publicId = root.publicId;
        actions.call("musicMatch.apply", {}, result => {
            if (!result.ok) return;
            // The dialog may have been closed and opened for another item meanwhile.
            if (publicId === root.publicId) root.close();
            DesktopToasts.success(result.value.message);
            root.applied(result.value);
        });
    }

    contentComponent: Item {
        id: steps
        /** What the title, the message and the buttons of the dialog leave of the window. */
        readonly property real room: Math.max(220, Math.min(560, root.maxDialogHeight() - 170))
        width: parent ? parent.width : 420
        implicitHeight: root.inComparison ? comparisonStep.height : candidateStep.height

        DesktopScrollArea {
            id: candidateStep
            width: parent.width
            height: Math.min(steps.room, contentHeight)
            contentHeight: candidateColumn.implicitHeight
            visible: !root.inComparison

            Column {
                id: candidateColumn
                width: parent.width
                spacing: 8

                DesktopErrorText {
                    width: parent.width
                    text: root.candidatesError
                }

                Row {
                    spacing: 8

                    DesktopButton {
                        id: retryCandidatesButton
                        objectName: "mbRetryCandidatesButton"
                        visible: root.candidatesError.length > 0
                        text: "Retry search"
                        size: "sm"
                        variant: "outline"
                        enabled: !root.candidatesLoading
                        onClicked: root.loadCandidates()
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: root.candidatesLoading
                    text: "Searching MusicBrainz…"
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    width: parent.width
                    visible: !root.candidatesLoading && root.candidatesError.length === 0 && text.length > 0
                    objectName: "mbNoCandidates"
                    text: root.match.nothingFound
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    spacing: 8

                    ArrowGroup {}

                    Repeater {
                        model: root.candidateEntries
                        delegate: Rectangle {
                            readonly property var entry: modelData
                            width: parent.width
                            height: entryColumn.implicitHeight + 18
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: entryColumn
                                x: 10
                                y: 9
                                width: parent.width - 20
                                spacing: 4

                                Row {
                                    width: parent.width
                                    spacing: 8

                                    DesktopText {
                                        width: parent.width - scoreText.width - pickButton.width - 16
                                        text: entry.text
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                    DesktopText {
                                        id: scoreText
                                        text: "Score " + entry.score
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    DesktopButton {
                                        id: pickButton
                                        text: "Compare"
                                        Accessible.name: text + ": " + entry.text
                                        size: "sm"
                                        variant: "outline"
                                        enabled: !root.candidatesLoading
                                        onClicked: root.pickCandidate(entry.id)
                                    }
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: entry.details.length > 0
                                    text: entry.details
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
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
                        objectName: "mbSearchTitleField"
                        width: root.itemType === "artist" ? parent.width - searchButton.width - 8 : (parent.width - searchButton.width - 16) / 2
                        label: root.itemType === "artist" ? "Name" : "Title"
                        text: root.searchTitle
                        onTextChanged: if (text !== root.searchTitle) root.searchTitle = text
                        onAccepted: root.search()
                    }

                    DesktopTextField {
                        objectName: "mbSearchArtistField"
                        visible: root.itemType !== "artist"
                        width: (parent.width - searchButton.width - 16) / 2
                        label: "Artist"
                        text: root.searchArtist
                        onTextChanged: if (text !== root.searchArtist) root.searchArtist = text
                        onAccepted: root.search()
                    }

                    DesktopButton {
                        id: searchButton
                        anchors.bottom: parent.bottom
                        objectName: "mbSearchButton"
                        text: "Search"
                        size: "sm"
                        variant: "secondary"
                        enabled: !root.candidatesLoading && root.searchTitle.trim().length > 0
                        onClicked: root.search()
                    }
                }
            }
        }

        Column {
            id: comparisonStep
            width: parent.width
            spacing: 10
            visible: root.inComparison

            component Message: DesktopText {
                width: parent.width
                visible: text.length > 0
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Message { text: root.comparisonLoading ? "Comparing with MusicBrainz…" : "" }
            Message { objectName: "mbChangedNotice"; text: root.comparisonLoading ? "" : root.match.notice }
            DesktopErrorText {
                width: parent.width
                text: root.comparisonLoading ? "" : [root.applyError, root.comparisonError].filter(part => part.length > 0).join(" ")
            }

            MusicBrainzComparison {
                objectName: "mbComparisonList"
                width: parent.width
                height: Math.max(120, Math.min(contentHeight, steps.room - 100))
                visible: root.compared && !root.comparisonLoading
                entries: rowsWatch.state || []
                ticks: root.ticks
                artistActions: root.artistActions
                busy: root.applying
                onTicked: (key, on) => root.setTick(key, on)
            }

            Row {
                spacing: 8

                DesktopButton {
                    objectName: "mbComparisonBackButton"
                    text: "Back"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.applying
                    onClicked: root.backToCandidates()
                }
                DesktopButton {
                    objectName: "mbRetryComparisonButton"
                    visible: !root.compared && !root.comparisonLoading
                    text: "Try again"
                    size: "sm"
                    variant: "outline"
                    onClicked: root.loadComparison()
                }
                DesktopButton {
                    objectName: "mbReloadComparisonButton"
                    visible: root.comparisonStale && !root.comparisonLoading
                    text: "Reload comparison"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.loadComparison()
                }
                DesktopButton {
                    objectName: "mbApplyButton"
                    visible: root.compared && !root.comparisonLoading
                    text: root.applying ? "Applying…" : "Apply"
                    size: "sm"
                    variant: "primary"
                    enabled: !root.applying
                    onClicked: root.applyMatch()
                }
            }
        }
    }

    onClosed: actions.call("musicMatch.close")
}
