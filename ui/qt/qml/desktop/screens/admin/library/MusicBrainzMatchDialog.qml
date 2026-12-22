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

    property var api: null
    property string itemType: "album"
    property string publicId: ""
    property string itemTitle: ""
    property string itemArtist: ""

    property string searchTitle: ""
    property string searchArtist: ""
    property bool candidatesLoading: false
    property string candidatesError: ""
    property var candidates: null
    property var candidateEntries: []

    property string selectedCandidateId: ""
    property bool comparisonLoading: false
    property string comparisonError: ""
    property var comparison: null
    property bool applying: false
    property string applyError: ""
    property bool comparisonStale: false

    property var ticks: ({})
    /** Names the rows that differ from those of the comparison that a reload replaced. */
    property string changedNotice: ""
    /** Counts the reads: the answer to one that another item, search or candidate replaced is dropped. */
    property int generation: 0

    /** A track whose song has none on the release, or the other way round, is not written. */
    readonly property var pairedTracks: root.comparison === null ? []
        : root.comparison.tracks.filter(track => track.song && track.release)
    readonly property var fieldRows: root.comparison === null ? []
        : root.comparison.fields.concat(...root.pairedTracks.map(track => track.fields))
    readonly property var creditRows: root.comparison === null ? []
        : [root.comparison.credits].concat(root.pairedTracks.map(track => track.credits)).filter(row => row)
    /** The merges and removals that stand: each needs every credits row it names to be ticked. */
    readonly property var artistActions: root.comparison === null ? []
        : root.comparison.artistActions.filter(action => action.requiredRows.every(key => root.ticks[key] === true))

    signal applied(var result)
    readonly property bool inComparison: root.selectedCandidateId.length > 0

    MusicBrainzMatchText { id: texts }

    function matchErrorText(response, fallback) {
        if (!response) return fallback;
        if (response.status === 503) return "MusicBrainz is unavailable. Try again later.";
        if (response.status === 409) {
            const reason = String(response.errorReason || response.errorCode || "");
            if (reason === "match_stale") return "This item changed since you opened the comparison. Nothing was written."
                + " Reload the comparison to see what changed; every tick goes back to its default.";
            if (reason === "match_busy") return "Another change to this item was being saved at the same time. Nothing was written; apply again.";
            if (reason === "cover_refused") return "The Cover Art Archive refused the cover. Nothing was written; untick the cover to apply the rest.";
            if (reason === "musicbrainz_rejected") return "MusicBrainz rejected the request.";
            return response.error ? String(response.error) : "The match could not be completed.";
        }
        if (response.status === 404) {
            const reason = String(response.errorReason || response.errorCode || "");
            if (reason === "item_not_found") return "This item no longer exists. Close this dialog and reload the page.";
            if (reason === "candidate_not_found") return "MusicBrainz no longer has this candidate. Go back and search again.";
            return response.error ? String(response.error) : fallback;
        }
        if (response.status === 422) return "The server did not accept the selection. Reload the page and match again.";
        return response.error ? String(response.error) : fallback;
    }

    function isStaleResponse(response) {
        if (!response || response.status !== 409) return false;
        const reason = String(response.errorReason || response.errorCode || "");
        return reason === "match_stale" || String(response.error || "").toLowerCase().indexOf("stale") >= 0;
    }

    function countOf(count, one, many) { return count + " " + (Number(count) === 1 ? one : many); }

    /** Names what an apply wrote. */
    function appliedMessage(result) {
        const merged = (result.mergedArtists || []).length;
        const removed = (result.removedArtists || []).length;
        const parts = (result.fields || []).map(field => texts.fieldLabel(field, root.itemType));
        if (result.creditsChanged) parts.push("artist credits");
        if (result.songsChanged > 0) parts.push(root.countOf(result.songsChanged, "song", "songs"));
        if (merged > 0) parts.push(root.countOf(merged, "artist", "artists") + " merged");
        if (removed > 0) parts.push(root.countOf(removed, "artist", "artists") + " removed");
        return parts.length > 0 ? "Matched with MusicBrainz: " + parts.join(", ") + "."
            : "Matched with MusicBrainz; nothing needed to change.";
    }

    function candidateScore(entry) {
        return entry && entry.score !== undefined && entry.score !== null ? String(Math.round(Number(entry.score))) : "—";
    }

    function releaseCandidateText(entry) {
        const parts = [];
        if (entry.artistCredit) parts.push(String(entry.artistCredit));
        if (entry.date) parts.push(String(entry.date));
        if (entry.country) parts.push(String(entry.country));
        if (entry.status) parts.push(String(entry.status));
        const counts = [];
        if (entry.trackCount !== undefined) counts.push(root.countOf(entry.trackCount, "track", "tracks"));
        if (entry.mediumCount !== undefined) counts.push(root.countOf(entry.mediumCount, "medium", "media"));
        if (counts.length > 0) parts.push(counts.join(", "));
        if (entry.labels && entry.labels.length > 0) parts.push(entry.labels.join(", "));
        if (entry.catalogNumbers && entry.catalogNumbers.length > 0) parts.push(entry.catalogNumbers.join(", "));
        if (entry.formats && entry.formats.length > 0) parts.push(entry.formats.join(", "));
        if (entry.barcode) parts.push("Barcode " + String(entry.barcode));
        if (entry.releaseGroupType) parts.push(String(entry.releaseGroupType));
        if (entry.hasFrontCover) parts.push("Front cover");
        return parts.join(" · ");
    }

    /** A recording appears on many releases; the first three tell which one it is. */
    function recordingCandidateText(entry) {
        const releases = (entry.releases || []).map(release => [release.title, release.date, release.country, release.status,
            release.trackCount ? root.countOf(release.trackCount, "track", "tracks") : ""].filter(part => part).join(" · "));
        const lines = [[entry.artistCredit, entry.lengthMs ? texts.length(entry.lengthMs / 1000) : ""].filter(part => part).join(" · ")]
            .concat(releases.slice(0, 3));
        if (releases.length > 3) lines.push("and " + root.countOf(releases.length - 3, "more release", "more releases"));
        return lines.filter(line => line.length > 0).join("\n");
    }

    function artistCandidateText(entry) {
        const parts = [];
        const life = function(beginValue, endValue, ended) {
            if (!beginValue && !endValue && !ended) return "";
            const until = endValue ? String(endValue).slice(0, 4) : (ended ? "?" : "present");
            return (beginValue ? String(beginValue).slice(0, 4) : "?") + "–" + until;
        };
        const span = life(entry.lifeSpanBegin, entry.lifeSpanEnd, entry.ended === true);
        if (span.length > 0) parts.push(span);
        if (entry.type) parts.push(String(entry.type));
        if (entry.country) parts.push(String(entry.country));
        if (entry.sortName) parts.push("Sort: " + String(entry.sortName));
        return parts.join(" · ");
    }

    function buildCandidateEntries() {
        if (!root.candidates || !Array.isArray(root.candidates.candidates)) {
            root.candidateEntries = [];
            return;
        }
        const out = [];
        const list = root.candidates.candidates;
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i];
            let mainText = "";
            let metaText = "";
            if (root.itemType === "album") {
                mainText = String(entry.title || "");
                metaText = releaseCandidateText(entry);
            } else if (root.itemType === "song") {
                mainText = String(entry.title || "");
                metaText = recordingCandidateText(entry);
            } else {
                mainText = String(entry.name || entry.title || "");
                metaText = artistCandidateText(entry);
            }
            out.push({
                id: String(entry.id || ""),
                mainText: mainText + (entry.disambiguation ? " (" + entry.disambiguation + ")" : ""),
                metaText: metaText,
                score: candidateScore(entry)
            });
        }
        root.candidateEntries = out;
    }

    function openWith(type, id, titleText, artistText) {
        root.itemType = String(type || "album");
        root.publicId = String(id || "");
        root.itemTitle = String(titleText || "");
        root.itemArtist = artistText !== undefined && artistText !== null ? String(artistText) : "";
        root.searchTitle = root.itemTitle;
        root.searchArtist = root.itemType === "artist" ? "" : root.itemArtist;
        root.candidates = null;
        root.candidateEntries = [];
        root.candidatesError = "";
        root.selectedCandidateId = "";
        root.comparison = null;
        root.comparisonError = "";
        root.comparisonStale = false;
        root.applyError = "";
        root.applying = false;
        root.comparisonLoading = false;
        root.ticks = ({});
        root.changedNotice = "";
        root.open();
        root.loadCandidates(false);
    }

    function candidatesPath() {
        return "/api/admin/metadata/match/" + encodeURIComponent(root.itemType)
            + "/" + encodeURIComponent(root.publicId) + "/candidates";
    }

    function loadCandidates(useSearch) {
        if (!root.api) {
            root.candidatesError = "Administrator API is not available.";
            root.candidatesLoading = false;
            return;
        }
        root.candidatesLoading = true;
        root.candidatesError = "";
        const generation = ++root.generation;
        const finish = function(response) {
            if (generation !== root.generation) return;
            root.candidatesLoading = false;
            if (!response || !response.ok) {
                root.candidatesError = root.matchErrorText(response, "The search failed. Try again.");
                return;
            }
            root.candidates = response.data && response.data.data ? response.data.data : null;
            if (root.candidates) {
                if (root.candidates.title !== undefined) root.searchTitle = String(root.candidates.title || "");
                if (root.itemType !== "artist") {
                    root.searchArtist = root.candidates.artist !== null && root.candidates.artist !== undefined
                        ? String(root.candidates.artist) : "";
                }
                root.buildCandidateEntries();
            }
        };
        if (useSearch === true) {
            const query = { title: root.searchTitle.trim() };
            if (root.itemType !== "artist") query.artist = root.searchArtist.trim();
            root.api.getWithQuery(root.candidatesPath(), query, finish);
        } else {
            root.api.get(root.candidatesPath(), finish);
        }
    }

    function search() {
        if (root.candidatesLoading || root.searchTitle.trim().length === 0) return;
        root.loadCandidates(true);
    }

    function pickCandidate(candidateId) {
        root.selectedCandidateId = String(candidateId);
        root.comparison = null;
        root.comparisonError = "";
        root.applyError = "";
        root.comparisonStale = false;
        root.changedNotice = "";
        root.loadComparison(root.selectedCandidateId);
    }

    function comparisonPath() {
        return "/api/admin/metadata/match/" + encodeURIComponent(root.itemType)
            + "/" + encodeURIComponent(root.publicId) + "/comparison";
    }

    function loadComparison(candidateId) {
        if (!root.api) {
            root.comparisonError = "Administrator API is not available.";
            root.comparisonLoading = false;
            return;
        }
        root.comparisonLoading = true;
        root.comparisonError = "";
        root.applyError = "";
        const generation = ++root.generation;
        root.api.getWithQuery(root.comparisonPath(), { candidate: String(candidateId) }, function(response) {
            if (generation !== root.generation) return;
            root.comparisonLoading = false;
            if (!response || !response.ok) {
                root.comparisonError = root.matchErrorText(response, "The comparison failed. Try again.");
                return;
            }
            root.showComparison(response.data && response.data.data ? response.data.data : null);
        });
    }

    /** Shows a comparison with its own ticks, and says how it differs from the one it takes the place of. */
    function showComparison(comparison) {
        const before = {};
        if (root.comparison !== null)
            for (const row of root.fieldRows.concat(root.creditRows)) before[row.key] = JSON.stringify(row.current);
        const reloaded = root.comparison !== null;
        root.comparisonStale = false;
        root.comparison = comparison;
        const ticks = {};
        for (const row of root.fieldRows.concat(root.creditRows)) ticks[row.key] = row.ticked === true;
        for (const action of comparison ? comparison.artistActions : []) ticks[texts.actionKey(action)] = action.ticked === true;
        root.ticks = ticks;
        if (!reloaded || comparison === null) return;
        const labels = texts.rowLabels(comparison);
        const changed = root.fieldRows.concat(root.creditRows)
            .filter(row => before[row.key] !== undefined && before[row.key] !== JSON.stringify(row.current)).map(row => labels[row.key]);
        root.changedNotice = "This item changed since you opened the comparison. Every tick is back to its default."
            + (changed.length > 0 ? " Changed since then: " + changed.join(", ") + "." : "");
    }

    function setTick(key, checked) {
        const next = Object.assign({}, root.ticks);
        next[key] = checked;
        root.ticks = next;
    }

    /** The ticked rows that would change something, with the value they showed, and every merge or removal, applied or kept. */
    function buildApplyBody() {
        const applied = root.artistActions.filter(action => root.ticks[texts.actionKey(action)] === true).map(action => action.artistPublicId);
        return {
            candidate: String(root.comparison.candidateId || root.selectedCandidateId),
            fields: root.fieldRows.filter(row => root.ticks[row.key] === true && row.changes && !row.locked)
                .map(row => ({ key: row.key, current: row.current })),
            credits: root.creditRows.filter(row => root.ticks[row.key] === true && row.changes)
                .map(row => ({ key: row.key, current: row.current.map(credit =>
                    ({ artistPublicId: credit.artistPublicId, role: credit.role, creditedName: credit.creditedName })) })),
            artistActions: applied,
            keptArtists: root.comparison.artistActions.map(action => action.artistPublicId).filter(id => applied.indexOf(id) < 0)
        };
    }

    function applyMatch() {
        if (root.applying || !root.comparison || !root.api) return;
        const body = root.buildApplyBody();
        root.applying = true;
        root.applyError = "";
        const path = "/api/admin/metadata/match/" + encodeURIComponent(root.itemType)
            + "/" + encodeURIComponent(root.publicId) + "/apply";
        root.api.post(path, body, function(response) {
            root.applying = false;
            if (!response || !response.ok) {
                root.comparisonStale = root.isStaleResponse(response);
                root.applyError = root.matchErrorText(response, "The match could not be applied.");
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            root.close();
            DesktopToasts.success(root.appliedMessage(result));
            root.applied(result);
        });
    }

    function backToCandidates() {
        ++root.generation;
        root.candidatesLoading = false;
        root.comparisonLoading = false;
        root.selectedCandidateId = "";
        root.comparison = null;
        root.comparisonError = "";
        root.applyError = "";
        root.comparisonStale = false;
    }

    function reloadComparison() {
        if (root.selectedCandidateId.length === 0) return;
        root.comparisonStale = false;
        root.applyError = "";
        root.loadComparison(root.selectedCandidateId);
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

                DesktopText {
                    width: parent.width
                    visible: root.candidatesError.length > 0
                    text: root.candidatesError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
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
                        onClicked: root.loadCandidates(true)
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
                    visible: !root.candidatesLoading && root.candidatesError.length === 0
                        && root.candidates !== null && root.candidateEntries.length === 0
                    objectName: "mbNoCandidates"
                    text: {
                        if (root.candidates === null) return "";
                        const noun = ({ album: "release", song: "recording", artist: "artist" })[root.itemType];
                        return "No MusicBrainz " + noun + " matches “" + root.candidates.title + "”"
                            + (root.candidates.artist ? " by “" + root.candidates.artist + "”" : "")
                            + (root.itemType === "artist" ? ". Edit the name below and search again."
                                : ". Edit the title or artist below and search again.");
                    }
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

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
                                    text: entry.mainText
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
                                    size: "sm"
                                    variant: "outline"
                                    enabled: !root.candidatesLoading && !root.applying
                                    onClicked: root.pickCandidate(entry.id)
                                }
                            }

                            DesktopText {
                                width: parent.width
                                visible: entry.metaText.length > 0
                                text: entry.metaText
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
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
            Message { objectName: "mbChangedNotice"; text: root.comparisonLoading ? "" : root.changedNotice }
            Message {
                text: root.comparisonLoading ? "" : [root.applyError, root.comparisonError].filter(part => part.length > 0).join(" ")
                color: DesktopTheme.color.destructive
            }

            MusicBrainzComparison {
                objectName: "mbComparisonList"
                width: parent.width
                height: Math.max(120, Math.min(contentHeight, steps.room - 100))
                visible: root.comparison !== null && !root.comparisonLoading
                comparison: root.comparison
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
                    visible: root.comparison === null && !root.comparisonLoading
                    text: "Try again"
                    size: "sm"
                    variant: "outline"
                    onClicked: root.loadComparison(root.selectedCandidateId)
                }
                DesktopButton {
                    objectName: "mbReloadComparisonButton"
                    visible: root.comparisonStale && !root.comparisonLoading
                    text: "Reload comparison"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.reloadComparison()
                }
                DesktopButton {
                    objectName: "mbApplyButton"
                    visible: root.comparison !== null && !root.comparisonLoading
                    text: root.applying ? "Applying…" : "Apply"
                    size: "sm"
                    variant: "primary"
                    enabled: !root.applying
                    onClicked: root.applyMatch()
                }
            }
        }
    }

    onRejected: root.backToCandidates()
}
