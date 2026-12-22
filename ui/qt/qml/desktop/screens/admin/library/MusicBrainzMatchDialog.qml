import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * MusicBrainz matching dialog: search candidates, compare the chosen candidate row by row and
 * apply the ticked field, credit and artist-action rows.
 */
DesktopDialog {
    id: root
    objectName: "musicBrainzMatchDialog"
    title: "Match with MusicBrainz"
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
    property var fieldRows: []
    property var creditRows: []
    property var artistActions: []
    property string tracksSummary: ""

    signal applied(var result)
    readonly property bool inComparison: root.selectedCandidateId.length > 0

    Binding {
        target: root.confirmButton
        property: "visible"
        value: true
    }

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function matchErrorText(response, fallback) {
        if (!response) return fallback;
        if (response.status === 503) return "MusicBrainz is unavailable. Try again later.";
        if (response.status === 409) {
            const reason = String(response.errorReason || response.errorCode || "");
            if (reason === "match_stale") return "This item changed since you opened the comparison.";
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

    function valueText(value) {
        if (value === null || value === undefined) return "—";
        if (Array.isArray(value)) return value.length === 0 ? "—" : value.join(", ");
        if (typeof value === "boolean") return value ? "Yes" : "No";
        if (typeof value === "object") return JSON.stringify(value);
        return String(value);
    }

    function fieldLabel(field, owner) {
        const labels = {
            mbid: "MusicBrainz ID",
            releaseMbid: "Release ID",
            title: "Title",
            year: "Year",
            label: "Label",
            catalogNumber: "Catalog number",
            barcode: "Barcode",
            country: "Country",
            disambiguation: "Disambiguation",
            genres: "Genres",
            cover: "Cover",
            track: "Track",
            disc: "Disc",
            name: "Name",
            sortName: "Sort name",
            type: "Type",
            lifeSpanBegin: "Began",
            lifeSpanEnd: "Ended"
        };
        if (field === "mbid") {
            if (owner === "album") return "Release group ID";
            if (owner === "song") return "Recording ID";
            return "Artist ID";
        }
        return labels[field] !== undefined ? labels[field] : String(field);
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
        if (entry.disambiguation) parts.push(String(entry.disambiguation));
        const counts = [];
        if (entry.trackCount !== undefined) counts.push(String(entry.trackCount) + " tracks");
        if (entry.mediumCount !== undefined) counts.push(String(entry.mediumCount) + " discs");
        if (counts.length > 0) parts.push(counts.join(", "));
        if (entry.labels && entry.labels.length > 0) parts.push(entry.labels.join(", "));
        if (entry.catalogNumbers && entry.catalogNumbers.length > 0) parts.push(entry.catalogNumbers.join(", "));
        if (entry.formats && entry.formats.length > 0) parts.push(entry.formats.join(", "));
        if (entry.barcode) parts.push("Barcode " + String(entry.barcode));
        if (entry.releaseGroupType) parts.push(String(entry.releaseGroupType));
        if (entry.hasFrontCover) parts.push("Front cover");
        return parts.join(" · ");
    }

    function recordingCandidateText(entry) {
        const parts = [];
        if (entry.artistCredit) parts.push(String(entry.artistCredit));
        if (entry.lengthMs !== null && entry.lengthMs !== undefined) {
            const seconds = Math.round(Number(entry.lengthMs) / 1000);
            const remainder = seconds % 60;
            parts.push(Math.floor(seconds / 60) + ":" + (remainder < 10 ? "0" : "") + String(remainder));
        }
        if (entry.disambiguation) parts.push(String(entry.disambiguation));
        if (entry.releases && entry.releases.length > 0) parts.push(entry.releases.length + " releases");
        return parts.join(" · ");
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
        if (entry.disambiguation) parts.push(String(entry.disambiguation));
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
                mainText: mainText,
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
        root.ticks = ({});
        root.fieldRows = [];
        root.creditRows = [];
        root.artistActions = [];
        root.tracksSummary = "";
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
        const finish = function(response) {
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
        root.api.getWithQuery(root.comparisonPath(), { candidate: String(candidateId) }, function(response) {
            root.comparisonLoading = false;
            if (!response || !response.ok) {
                root.comparisonError = root.matchErrorText(response, "The comparison failed. Try again.");
                return;
            }
            root.comparison = response.data && response.data.data ? response.data.data : null;
            root.comparisonStale = false;
            root.buildComparisonModels();
        });
    }

    function comparisonFieldRowsRaw(comparison) {
        const rows = [];
        if (!comparison) return rows;
        const own = comparison.fields ? comparison.fields : [];
        for (let i = 0; i < own.length; ++i) rows.push({ row: own[i], songTitle: null });
        const tracks = comparison.tracks ? comparison.tracks : [];
        for (let t = 0; t < tracks.length; ++t) {
            const track = tracks[t];
            if (track.song === null || track.song === undefined || track.release === null || track.release === undefined) continue;
            const fields = track.fields ? track.fields : [];
            for (let f = 0; f < fields.length; ++f) {
                rows.push({ row: fields[f], songTitle: String(track.song.title || "") });
            }
        }
        return rows;
    }

    function comparisonCreditsRowsRaw(comparison) {
        const rows = [];
        if (!comparison) return rows;
        if (comparison.credits !== null && comparison.credits !== undefined) rows.push({ row: comparison.credits, songTitle: null });
        const tracks = comparison.tracks ? comparison.tracks : [];
        for (let t = 0; t < tracks.length; ++t) {
            const track = tracks[t];
            if (track.song === null || track.song === undefined || track.release === null || track.release === undefined) continue;
            if (track.credits !== null && track.credits !== undefined) rows.push({ row: track.credits, songTitle: String(track.song.title || "") });
        }
        return rows;
    }

    function creditsText(list) {
        if (!list || !Array.isArray(list) || list.length === 0) return "—";
        const names = [];
        for (let i = 0; i < list.length; ++i) {
            const credit = list[i];
            const name = credit.creditedName ? String(credit.creditedName)
                : (credit.artist && credit.artist.name ? String(credit.artist.name) : "");
            if (name.length > 0) names.push(name + (credit.role ? " (" + String(credit.role) + ")" : ""));
        }
        return names.length > 0 ? names.join(", ") : "—";
    }

    function buildComparisonModels() {
        const comparison = root.comparison;
        if (!comparison) {
            root.fieldRows = [];
            root.creditRows = [];
            root.artistActions = [];
            root.tracksSummary = "";
            root.ticks = ({});
            return;
        }
        const defaultTicks = {};
        const fieldEntries = [];
        const rawFields = comparisonFieldRowsRaw(comparison);
        for (let i = 0; i < rawFields.length; ++i) {
            const row = rawFields[i].row;
            const baseLabel = root.fieldLabel(row.field, comparison.type);
            const label = rawFields[i].songTitle !== null ? baseLabel + " for “" + rawFields[i].songTitle + "”" : baseLabel;
            defaultTicks[row.key] = row.ticked === true;
            fieldEntries.push({
                key: String(row.key),
                label: label,
                currentText: root.valueText(row.current),
                proposedText: root.valueText(row.proposed),
                changes: row.changes === true,
                locked: row.locked === true
            });
        }
        const creditEntries = [];
        const rawCredits = comparisonCreditsRowsRaw(comparison);
        for (let i = 0; i < rawCredits.length; ++i) {
            const row = rawCredits[i].row;
            const baseLabel = "Artist credits";
            const label = rawCredits[i].songTitle !== null ? baseLabel + " for “" + rawCredits[i].songTitle + "”" : baseLabel;
            defaultTicks[row.key] = row.ticked === true;
            creditEntries.push({
                key: String(row.key),
                label: label,
                currentText: root.creditsText(row.current),
                proposedText: root.creditsText(row.proposed),
                changes: row.changes === true
            });
        }
        const actions = comparison.artistActions ? comparison.artistActions : [];
        for (let i = 0; i < actions.length; ++i) {
            const action = actions[i];
            defaultTicks["artist:" + String(action.artistPublicId)] = action.ticked === true;
        }
        root.fieldRows = fieldEntries;
        root.creditRows = creditEntries;
        root.ticks = defaultTicks;
        root.rebuildArtistActions();

        const tracks = comparison.tracks ? comparison.tracks : [];
        let paired = 0;
        let releaseOnly = 0;
        let localOnly = 0;
        for (let i = 0; i < tracks.length; ++i) {
            if (tracks[i].song && tracks[i].release) paired += 1;
            else if (!tracks[i].song) releaseOnly += 1;
            else localOnly += 1;
        }
        const parts = [paired + (paired === 1 ? " paired track" : " paired tracks")];
        if (releaseOnly > 0) parts.push(releaseOnly + " not in your library");
        if (localOnly > 0) parts.push(localOnly + (localOnly === 1 ? " file without a track" : " files without a track"));
        root.tracksSummary = parts.join(" · ") + ". Only paired tracks are written.";
    }

    function actionKey(action) {
        return "artist:" + String(action.artistPublicId);
    }

    function rebuildArtistActions() {
        const comparison = root.comparison;
        if (!comparison) {
            root.artistActions = [];
            return;
        }
        const actions = comparison.artistActions ? comparison.artistActions : [];
        const standing = [];
        for (let i = 0; i < actions.length; ++i) {
            const action = actions[i];
            const required = action.requiredRows ? action.requiredRows : [];
            let stands = true;
            for (let r = 0; r < required.length; ++r) {
                if (root.ticks[required[r]] !== true) { stands = false; break; }
            }
            if (!stands) continue;
            const key = root.actionKey(action);
            let label = "";
            if (action.kind === "merge") {
                const targetName = action.target && action.target.name ? String(action.target.name) : "another artist";
                label = "Merge " + String(action.artistName || "") + " into " + targetName;
            } else {
                label = "Remove " + String(action.artistName || "");
            }
            standing.push({
                key: key,
                artistPublicId: String(action.artistPublicId),
                label: label
            });
        }
        root.artistActions = standing;
    }

    function setTick(key, checked) {
        const next = {};
        const keys = Object.keys(root.ticks);
        for (let i = 0; i < keys.length; ++i) next[keys[i]] = root.ticks[keys[i]];
        next[key] = checked === true;
        root.ticks = next;
        root.rebuildArtistActions();
    }

    function buildApplyBody() {
        const comparison = root.comparison;
        if (!comparison) return null;
        const fields = [];
        const rawFields = comparisonFieldRowsRaw(comparison);
        for (let i = 0; i < rawFields.length; ++i) {
            const row = rawFields[i].row;
            if (root.ticks[row.key] === true && row.changes === true && row.locked !== true) {
                fields.push({ key: String(row.key), current: row.current });
            }
        }
        const credits = [];
        const rawCredits = comparisonCreditsRowsRaw(comparison);
        for (let i = 0; i < rawCredits.length; ++i) {
            const row = rawCredits[i].row;
            if (root.ticks[row.key] === true && row.changes === true) {
                const current = [];
                const source = row.current ? row.current : [];
                for (let c = 0; c < source.length; ++c) {
                    current.push({
                        artistPublicId: String(source[c].artistPublicId),
                        role: source[c].role !== undefined ? source[c].role : null,
                        creditedName: String(source[c].creditedName)
                    });
                }
                credits.push({ key: String(row.key), current: current });
            }
        }
        const actions = comparison.artistActions ? comparison.artistActions : [];
        const artistActions = [];
        for (let i = 0; i < actions.length; ++i) {
            const action = actions[i];
            const required = action.requiredRows ? action.requiredRows : [];
            let stands = true;
            for (let r = 0; r < required.length; ++r) {
                if (root.ticks[required[r]] !== true) { stands = false; break; }
            }
            if (stands && root.ticks[root.actionKey(action)] === true) {
                artistActions.push(String(action.artistPublicId));
            }
        }
        const keptArtists = [];
        for (let i = 0; i < actions.length; ++i) {
            const id = String(actions[i].artistPublicId);
            if (artistActions.indexOf(id) < 0) keptArtists.push(id);
        }
        return {
            candidate: String(comparison.candidateId || root.selectedCandidateId),
            fields: fields,
            credits: credits,
            artistActions: artistActions,
            keptArtists: keptArtists
        };
    }

    function applyMatch() {
        if (root.applying || !root.comparison || !root.api) return;
        const body = root.buildApplyBody();
        if (!body) return;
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
            root.applied(result);
        });
    }

    function backToCandidates() {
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

    contentComponent: Component {
        DesktopScrollArea {
            width: parent ? parent.width : 420
            height: 480

            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: root.inComparison ? "Compare with MusicBrainz" : "Search MusicBrainz"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                }

                // Candidate step
                Column {
                    width: parent.width
                    spacing: 8
                    visible: !root.inComparison

                    DesktopText {
                        width: parent.width
                        text: "Match " + root.itemType + " “" + root.itemTitle + "”"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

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
                        text: "No MusicBrainz matches found. Edit the search and try again."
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
                            height: candidateColumn.implicitHeight + 18
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: candidateColumn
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
                                        text: "Pick"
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
                        }

                        DesktopTextField {
                            objectName: "mbSearchArtistField"
                            visible: root.itemType !== "artist"
                            width: (parent.width - searchButton.width - 16) / 2
                            label: "Artist"
                            text: root.searchArtist
                            onTextChanged: if (text !== root.searchArtist) root.searchArtist = text
                        }

                        DesktopButton {
                            id: searchButton
                            objectName: "mbSearchButton"
                            text: "Search"
                            size: "sm"
                            variant: "secondary"
                            enabled: !root.candidatesLoading && root.searchTitle.trim().length > 0
                            onClicked: root.search()
                        }
                    }
                }

                // Comparison step
                Column {
                    width: parent.width
                    spacing: 10
                    visible: root.inComparison

                    DesktopText {
                        width: parent.width
                        visible: root.comparisonLoading
                        text: "Loading comparison…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: !root.comparisonLoading && root.comparisonError.length > 0 && root.comparison === null

                        DesktopText {
                            width: parent.width
                            text: root.comparisonError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Row {
                            spacing: 8
                            DesktopButton {
                                id: backButton
                                objectName: "mbBackButton"
                                text: "Back"
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.backToCandidates()
                            }
                            DesktopButton {
                                id: retryComparisonButton
                                objectName: "mbRetryComparisonButton"
                                text: "Try again"
                                size: "sm"
                                variant: "outline"
                                onClicked: root.loadComparison(root.selectedCandidateId)
                            }
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.comparison !== null && !root.comparisonLoading

                        DesktopText {
                            width: parent.width
                            visible: root.applyError.length > 0
                            text: root.applyError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Row {
                            spacing: 8
                            visible: root.comparisonStale
                            DesktopButton {
                                id: reloadComparisonButton
                                objectName: "mbReloadComparisonButton"
                                text: "Reload comparison"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.reloadComparison()
                            }
                        }

                        DesktopText {
                            width: parent.width
                            text: "Fields"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.fieldRows.length === 0 && root.creditRows.length === 0
                            text: "No field changes are offered for this match."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            model: root.fieldRows
                            delegate: Rectangle {
                                readonly property var row: modelData
                                width: parent.width
                                height: fieldColumn.implicitHeight + 14
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.card
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Column {
                                    id: fieldColumn
                                    x: 8
                                    y: 7
                                    width: parent.width - 16
                                    spacing: 4

                                    DesktopCheckBox {
                                        width: parent.width
                                        text: row.label
                                        checked: root.ticks[row.key] === true
                                        enabled: !root.applying && row.changes && !row.locked
                                        onToggled: function(checked) { root.setTick(row.key, checked) }
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: "Current: " + row.currentText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: "MusicBrainz: " + row.proposedText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                    DesktopText {
                                        visible: row.locked || !row.changes
                                        width: parent.width
                                        text: row.locked ? "Locked field" : "No change"
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                }
                            }
                        }

                        Repeater {
                            model: root.creditRows
                            delegate: Rectangle {
                                readonly property var row: modelData
                                width: parent.width
                                height: creditColumn.implicitHeight + 14
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.card
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Column {
                                    id: creditColumn
                                    x: 8
                                    y: 7
                                    width: parent.width - 16
                                    spacing: 4

                                    DesktopCheckBox {
                                        width: parent.width
                                        text: row.label
                                        checked: root.ticks[row.key] === true
                                        enabled: !root.applying && row.changes
                                        onToggled: function(checked) { root.setTick(row.key, checked) }
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: "Current: " + row.currentText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: "MusicBrainz: " + row.proposedText
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                }
                            }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.tracksSummary.length > 0
                            text: root.tracksSummary
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.artistActions.length > 0
                            text: "Artists merged or removed"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            model: root.artistActions
                            delegate: DesktopCheckBox {
                                readonly property var actionEntry: modelData
                                width: parent.width
                                text: actionEntry.label
                                checked: root.ticks[actionEntry.key] === true
                                enabled: !root.applying
                                onToggled: function(checked) { root.setTick(actionEntry.key, checked) }
                            }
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
                                id: applyButton
                                objectName: "mbApplyButton"
                                text: root.applying ? "Applying…" : "Apply"
                                size: "sm"
                                variant: "primary"
                                enabled: !root.applying && root.comparison !== null
                                onClicked: root.applyMatch()
                            }
                        }
                    }
                }
            }
        }
    }

    onRejected: root.backToCandidates()
}
