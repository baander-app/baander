import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Video match review dialog with Search, Ordering (series only) and Files assignment steps.
 */
DesktopDialog {
    id: root
    objectName: "videoMatchDialog"
    title: "Review video match"
    confirmText: "Close"
    showCancel: false
    danger: false

    property var api: null
    property var review: null

    property string step: "search"
    property string notice: ""
    property string errorText: ""

    property string query: ""
    property var candidates: null
    property bool candidatesLoading: false
    property bool applyBusy: false

    property var orderingChoices: null
    property bool orderingLoading: false
    property string orderedSelection: ""
    property bool orderingBusy: false

    property var fileChoices: null
    property bool filesLoading: false
    property int filesPage: 1

    property var selectedFile: null
    property string assignmentKind: ""
    property var selectedEpisodes: []
    property var episodeChoices: null
    property bool episodesLoading: false
    property int episodesPage: 1
    property bool assignmentBusy: false
    property string assignmentError: ""
    property string orderingError: ""

    readonly property bool busy: root.applyBusy || root.orderingBusy || root.assignmentBusy

    signal applied(var result)

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function providerLabel(provider) {
        switch (String(provider)) {
        case "tmdb": return "TMDB";
        case "tvdb": return "TheTVDB";
        case "local": return "Local files";
        default: return String(provider);
        }
    }

    function problemMessage(problem) {
        switch (String(problem)) {
        case "disabled": return "This provider is switched off.";
        case "not_configured": return "This provider has no configured key.";
        case "unavailable": return "This provider is unavailable. Try again later.";
        case "login_failed": return "The provider could not authenticate. Check its configured key.";
        case "refused": return "The provider refused this request.";
        case "unmatched": return "Match this series before choosing an ordering.";
        case "not_found": return "The saved entry no longer exists at this provider.";
        default: return "The provider could not complete the request (" + String(problem) + ").";
        }
    }

    function kindLabel(kind) {
        if (kind === "series") return "Series";
        if (kind === "movie") return "Movie";
        return "File";
    }

    function openWith(reviewItem) {
        root.review = reviewItem;
        root.step = reviewItem && reviewItem.kind === "file" ? "files" : "search";
        root.notice = "";
        root.errorText = "";
        root.query = reviewItem ? String(reviewItem.title || "") : "";
        root.candidates = null;
        root.candidatesLoading = false;
        root.applyBusy = false;
        root.orderingChoices = null;
        root.orderingLoading = false;
        root.orderedSelection = "";
        root.orderingBusy = false;
        root.orderingError = "";
        root.fileChoices = null;
        root.filesLoading = false;
        root.filesPage = 1;
        root.selectedFile = null;
        root.assignmentKind = "";
        root.selectedEpisodes = [];
        root.episodeChoices = null;
        root.episodesLoading = false;
        root.episodesPage = 1;
        root.assignmentBusy = false;
        root.assignmentError = "";
        root.title = "Review video match";
        root.open();
        root.loadStep();
    }

    function ownerKind() {
        return root.review ? String(root.review.ownerKind || "movie") : "movie";
    }

    function ownerPublicId() {
        return root.review ? String(root.review.ownerPublicId || loginFallback()) : "";
    }

    function loginFallback() {
        return root.review ? String(root.review.publicId || "") : "";
    }

    function loadStep() {
        root.errorText = "";
        root.notice = "";
        if (root.step === "search") {
            return;
        }
        if (root.step === "ordering") {
            root.loadOrderings();
            return;
        }
        if (root.step === "files") {
            root.loadFiles(1);
        }
    }

    function changeStep(nextStep) {
        if (root.busy) return;
        root.step = nextStep;
        root.errorText = "";
        root.notice = "";
        root.selectedFile = null;
        root.assignmentError = "";
        root.loadStep();
    }

    function candidatesPath(kind, id) {
        return "/api/admin/video-matches/" + encodeURIComponent(kind) + "/" + encodeURIComponent(id) + "/candidates";
    }

    function searchCandidates() {
        if (root.candidatesLoading || root.applyBusy) return;
        if (root.query.trim().length === 0) {
            root.errorText = "Enter a title to search.";
            return;
        }
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            return;
        }
        root.candidatesLoading = true;
        root.errorText = "";
        const path = root.candidatesPath(root.ownerKind(), root.ownerPublicId());
        root.api.getWithQuery(path, { q: root.query.trim(), view: "search" }, function(response) {
            root.candidatesLoading = false;
            if (!response || !response.ok) {
                root.candidates = null;
                root.errorText = root.apiError(response, "The search failed. Try again.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || !data.providers) {
                root.candidates = null;
                root.errorText = "The video candidate response has no candidates.";
                return;
            }
            root.candidates = data;
        });
    }

    function applyCandidate(provider, candidateId) {
        if (root.applyBusy || root.candidatesLoading) return;
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            return;
        }
        root.applyBusy = true;
        root.errorText = "";
        const path = "/api/admin/video-matches/" + encodeURIComponent(root.ownerKind())
            + "/" + encodeURIComponent(root.ownerPublicId()) + "/apply";
        root.api.post(path, { provider: String(provider), candidateId: String(candidateId) }, function(response) {
            root.applyBusy = false;
            if (!response || !response.ok) {
                root.errorText = root.apiError(response, "The match could not be applied. Try again.");
                return;
            }
            root.applied(response.data && response.data.data ? response.data.data : {});
            root.errorText = "";
            root.step = root.ownerKind() === "series" ? "ordering" : "files";
            root.loadStep();
            root.notice = root.ownerKind() === "series"
                ? "Match applied. Review its ordering and file assignments."
                : "Match applied. Review its file assignments.";
        });
    }

    function loadOrderings() {
        if (!root.api) {
            root.orderingError = "Administrator API is not available.";
            root.orderingLoading = false;
            return;
        }
        root.orderingLoading = true;
        root.orderingError = "";
        const path = root.candidatesPath("series", root.ownerPublicId());
        root.api.getWithQuery(path, { view: "choices", collection: "orderings", page: 1, limit: 50 }, function(response) {
            root.orderingLoading = false;
            if (!response || !response.ok) {
                root.orderingChoices = null;
                root.orderingError = root.apiError(response, "Orderings could not be loaded.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || data.view !== "choices") {
                root.orderingChoices = null;
                root.orderingError = "The video edit response has no orderings.";
                return;
            }
            root.orderingChoices = data;
            root.orderedSelection = data.currentOrdering !== null && data.currentOrdering !== undefined
                ? String(data.currentOrdering) : "";
        });
    }

    function orderingOffered() {
        if (!root.orderingChoices || !root.orderingChoices.orderings) return false;
        const options = root.orderingChoices.orderings;
        for (let i = 0; i < options.length; ++i) {
            if (String(options[i].id) === root.orderedSelection) return true;
        }
        return false;
    }

    function saveOrdering() {
        if (root.orderingBusy || !root.review) return;
        if (root.orderedSelection.length === 0 || !root.orderingOffered()) {
            root.orderingError = "Choose an available ordering.";
            return;
        }
        if (!root.api) {
            root.orderingError = "Administrator API is not available.";
            return;
        }
        root.orderingBusy = true;
        root.orderingError = "";
        root.notice = "";
        const path = "/api/admin/video-matches/series/" + encodeURIComponent(root.ownerPublicId()) + "/ordering";
        root.api.put(path, { ordering: root.orderedSelection }, function(response) {
            root.orderingBusy = false;
            if (!response || !response.ok) {
                root.orderingError = root.apiError(response, "The ordering could not be saved. Try again.");
                return;
            }
            root.notice = "Ordering saved.";
            root.orderingError = "";
        });
    }

    function loadFiles(page) {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.filesLoading = false;
            return;
        }
        root.filesLoading = true;
        root.errorText = "";
        const path = root.candidatesPath(root.ownerKind(), root.ownerPublicId());
        const targetPage = Math.max(1, page);
        root.api.getWithQuery(path, { view: "choices", collection: "files", page: targetPage, limit: 50 }, function(response) {
            root.filesLoading = false;
            if (!response || !response.ok) {
                root.fileChoices = null;
                root.errorText = root.apiError(response, "Files could not be loaded.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || data.view !== "choices") {
                root.fileChoices = null;
                root.errorText = "The video edit response has no files.";
                return;
            }
            root.fileChoices = data;
            root.filesPage = targetPage;
        });
    }

    function extraKindLabel(kind) {
        return String(kind || "").replace(/_/g, " ");
    }

    function selectFile(file) {
        if (!file || root.assignmentBusy) return;
        root.selectedFile = file;
        root.assignmentError = "";
        root.notice = "";
        root.selectedEpisodes = file.episodePublicIds ? file.episodePublicIds.slice() : [];
        if (file.extraKind) root.assignmentKind = String(file.extraKind);
        else root.assignmentKind = root.ownerKind() === "series" ? "episodes" : "";
        root.episodeChoices = null;
        root.episodesPage = 1;
        if (root.assignmentKind === "episodes" && root.ownerKind() === "series") root.loadEpisodes(1);
    }

    function closeAssignment() {
        root.selectedFile = null;
        root.assignmentError = "";
        root.episodeChoices = null;
    }

    function loadEpisodes(page) {
        if (!root.api) {
            root.assignmentError = "Administrator API is not available.";
            root.episodesLoading = false;
            return;
        }
        root.episodesLoading = true;
        root.assignmentError = "";
        const path = root.candidatesPath("series", root.ownerPublicId());
        const targetPage = Math.max(1, page);
        root.api.getWithQuery(path, { view: "choices", collection: "episodes", page: targetPage, limit: 50 }, function(response) {
            root.episodesLoading = false;
            if (!response || !response.ok) {
                root.episodeChoices = null;
                root.assignmentError = root.apiError(response, "Episodes could not be loaded.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || data.view !== "choices") {
                root.episodeChoices = null;
                root.assignmentError = "The video edit response has no episodes.";
                return;
            }
            root.episodeChoices = data;
            root.episodesPage = targetPage;
        });
    }

    function episodeSelected(publicId) {
        return root.selectedEpisodes.indexOf(String(publicId)) >= 0;
    }

    function toggleEpisode(publicId, checked) {
        const id = String(publicId);
        const next = [];
        for (let i = 0; i < root.selectedEpisodes.length; ++i) {
            if (String(root.selectedEpisodes[i]) !== id) next.push(String(root.selectedEpisodes[i]));
        }
        if (checked) next.push(id);
        root.selectedEpisodes = next;
    }

    function episodeLabel(episode) {
        const prefix = episode.seasonNumber !== null && episode.seasonNumber !== undefined
            && episode.episodeNumber !== null && episode.episodeNumber !== undefined
            ? "S" + episode.seasonNumber + " E" + episode.episodeNumber + " · " : "";
        return prefix + String(episode.title || "");
    }

    function saveAssignment() {
        if (root.assignmentBusy || !root.selectedFile) return;
        if (root.assignmentKind.length === 0) {
            root.assignmentError = "Choose an assignment.";
            return;
        }
        if (root.assignmentKind === "episodes") {
            if (root.ownerKind() !== "series") {
                root.assignmentError = "Only series files can be assigned to episodes.";
                return;
            }
            if (root.selectedEpisodes.length === 0) {
                root.assignmentError = "Select at least one episode.";
                return;
            }
            if (root.episodesLoading || root.episodeChoices === null) {
                root.assignmentError = "Episodes must load before saving the assignment.";
                return;
            }
        }
        if (!root.api) {
            root.assignmentError = "Administrator API is not available.";
            return;
        }
        const body = root.assignmentKind === "episodes"
            ? { episodePublicIds: root.selectedEpisodes }
            : { extraKind: root.assignmentKind };
        root.assignmentBusy = true;
        root.assignmentError = "";
        root.notice = "";
        const path = "/api/admin/video-matches/files/" + encodeURIComponent(String(root.selectedFile.publicId)) + "/assignment";
        root.api.put(path, body, function(response) {
            root.assignmentBusy = false;
            if (!response || !response.ok) {
                root.assignmentError = root.apiError(response, "The file assignment could not be saved. Try again.");
                return;
            }
            root.notice = "File assignment saved.";
            root.assignmentError = "";
            root.selectedFile = null;
            root.episodeChoices = null;
            root.loadFiles(root.filesPage);
        });
    }

    contentComponent: Component {
        DesktopScrollArea {
            width: parent ? parent.width : 420
            height: 420

            Column {
                width: parent.width
                spacing: 10

                DesktopText {
                    width: parent.width
                    text: root.review ? String(root.review.title || "") : ""
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.review !== null && root.review.path !== null && root.review.path !== undefined
                        && String(root.review.path).length > 0
                    text: root.review && root.review.path ? String(root.review.path) : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.notice.length > 0
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.success
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.errorText.length > 0
                    text: root.errorText
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    spacing: 6

                    DesktopButton {
                        objectName: "videoMatchSearchStepButton"
                        text: "Search"
                        size: "sm"
                        variant: root.step === "search" ? "secondary" : "ghost"
                        enabled: !root.busy
                        onClicked: root.changeStep("search")
                    }

                    DesktopButton {
                        visible: root.review !== null && root.review.ownerKind === "series"
                        objectName: "videoMatchOrderingStepButton"
                        text: "Ordering"
                        size: "sm"
                        variant: root.step === "ordering" ? "secondary" : "ghost"
                        enabled: !root.busy
                        onClicked: root.changeStep("ordering")
                    }

                    DesktopButton {
                        objectName: "videoMatchFilesStepButton"
                        text: "Files"
                        size: "sm"
                        variant: root.step === "files" ? "secondary" : "ghost"
                        enabled: !root.busy
                        onClicked: root.changeStep("files")
                    }
                }

                Rectangle { width: parent.width; height: 1; color: DesktopTheme.color.border }

                // Search step
                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.step === "search"

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopTextField {
                            objectName: "videoMatchSearchField"
                            width: parent.width - searchButton.width - 8
                            label: "Search title"
                            text: root.query
                            onTextChanged: if (text !== root.query) root.query = text
                        }

                        DesktopButton {
                            id: searchButton
                            objectName: "videoMatchSearchButton"
                            text: root.candidatesLoading ? "Searching…" : "Search"
                            size: "sm"
                            variant: "primary"
                            enabled: !root.candidatesLoading && !root.applyBusy && root.query.trim().length > 0
                            onClicked: root.searchCandidates()
                        }
                    }

                    DesktopText {
                        width: parent.width
                        text: root.review !== null && root.review.ownerKind === "series"
                            ? "Applying a match resets the episode ordering and returns hand-assigned files to review."
                            : "Applying a match returns hand-assigned files to review."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.candidatesLoading
                        text: "Searching providers…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: !root.candidatesLoading && root.candidates !== null && root.candidates.providers.length === 0
                        text: "No configured provider is enabled for this title."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Repeater {
                        model: root.candidates && root.candidates.providers ? root.candidates.providers : []
                        delegate: Column {
                            id: providerDelegate
                            readonly property var providerEntry: modelData
                            width: parent.width
                            spacing: 6

                            DesktopText {
                                text: root.providerLabel(providerEntry.provider)
                                typeRole: DesktopTheme.text.body
                                color: DesktopTheme.color.foreground
                            }

                            DesktopText {
                                width: parent.width
                                visible: providerEntry.problem !== null && providerEntry.problem !== undefined
                                text: providerEntry.problem ? root.problemMessage(providerEntry.problem) : ""
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.destructive
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }

                            DesktopText {
                                width: parent.width
                                visible: (providerEntry.problem === null || providerEntry.problem === undefined)
                                    && providerEntry.candidates.length === 0
                                text: "No matching titles found."
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: providerDelegate.providerEntry.problem ? [] : providerDelegate.providerEntry.candidates
                                delegate: Rectangle {
                                    width: parent.width
                                    height: candidateRow.implicitHeight + 16
                                    radius: DesktopTheme.radius.md
                                    color: DesktopTheme.color.card
                                    border.color: DesktopTheme.color.border
                                    border.width: 1

                                    Row {
                                        id: candidateRow
                                        x: 8
                                        y: 8
                                        width: parent.width - 16
                                        spacing: 8

                                        DesktopText {
                                            width: parent.width - applyButton.width - 8
                                            text: String(modelData.title || "") + (modelData.year !== null && modelData.year !== undefined ? " (" + modelData.year + ")" : "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopButton {
                                            id: applyButton
                                            objectName: "videoMatchApplyCandidateButton-" + String(modelData.id || "")
                                            text: root.applyBusy ? "Applying…" : "Apply match"
                                            size: "sm"
                                            variant: "outline"
                                            enabled: !root.applyBusy && !root.candidatesLoading
                                            onClicked: root.applyCandidate(providerDelegate.providerEntry.provider, modelData.id)
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                // Ordering step
                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.step === "ordering"

                    DesktopText {
                        width: parent.width
                        text: "Changing the ordering places scanner-assigned files again and preserves hand-assigned files."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.orderingLoading
                        text: "Loading orderings…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.orderingError.length > 0
                        text: root.orderingError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        visible: !root.orderingLoading && root.orderingError.length > 0
                        text: "Retry orderings"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.loadOrderings()
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: !root.orderingLoading && root.orderingError.length === 0 && root.orderingChoices !== null

                        DesktopText {
                            width: parent.width
                            visible: root.orderingChoices !== null && root.orderingChoices.orderingProblem !== null
                                && root.orderingChoices.orderingProblem !== undefined
                            text: root.orderingChoices && root.orderingChoices.orderingProblem
                                ? root.problemMessage(root.orderingChoices.orderingProblem) : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopComboBox {
                            objectName: "videoMatchOrderingCombo"
                            width: parent.width
                            label: "Episode ordering"
                            options: {
                                const items = [];
                                const source = root.orderingChoices && root.orderingChoices.orderings ? root.orderingChoices.orderings : [];
                                for (let i = 0; i < source.length; ++i) {
                                    items.push({ label: String(source[i].label || source[i].id), value: String(source[i].id) });
                                }
                                return items;
                            }
                            value: root.orderedSelection
                            placeholderText: "Choose an ordering"
                            enabled: !root.orderingBusy && !root.orderingLoading
                            onOptionSelected: function(optionValue) { root.orderedSelection = optionValue }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.orderingChoices !== null && root.orderingChoices.currentOrdering
                                && !root.orderingOffered()
                            text: "The saved ordering is no longer offered. Choose an available ordering to replace it."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.warning
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopButton {
                            objectName: "videoMatchSaveOrderingButton"
                            text: root.orderingBusy ? "Saving…" : "Save ordering"
                            size: "sm"
                            variant: "primary"
                            enabled: !root.orderingBusy && !root.orderingLoading && root.orderingOffered()
                            onClicked: root.saveOrdering()
                        }
                    }
                }

                // Files step
                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.step === "files"

                    DesktopText {
                        width: parent.width
                        visible: root.filesLoading
                        text: "Loading files…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopButton {
                        visible: !root.filesLoading && root.fileChoices === null && root.errorText.length > 0
                        text: "Retry files"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.loadFiles(root.filesPage)
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: !root.filesLoading && root.fileChoices !== null

                        DesktopText {
                            width: parent.width
                            visible: root.fileChoices !== null && root.fileChoices.files !== null
                                && root.fileChoices.files.items.length === 0
                            text: "No files belong to this title."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }

                        Repeater {
                            model: root.fileChoices && root.fileChoices.files ? root.fileChoices.files.items : []
                            delegate: Rectangle {
                                readonly property var fileEntry: modelData
                                width: parent.width
                                height: fileRow.implicitHeight + 16
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.card
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Row {
                                    id: fileRow
                                    x: 8
                                    y: 8
                                    width: parent.width - 16
                                    spacing: 8

                                    DesktopText {
                                        width: parent.width - fileButton.width - 8
                                        text: String(fileEntry.path || "")
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WrapAnywhere
                                        elide: Text.ElideNone
                                    }

                                    DesktopButton {
                                        id: fileButton
                                        objectName: "videoMatchAssignFileButton-" + String(fileEntry.publicId || "")
                                        text: root.selectedFile && root.selectedFile.publicId === fileEntry.publicId ? "Edit assignment" : "Assign"
                                        size: "sm"
                                        variant: "outline"
                                        enabled: !root.assignmentBusy
                                        onClicked: root.selectFile(fileEntry)
                                    }
                                }
                            }
                        }

                        Row {
                            spacing: 8
                            visible: root.filesPage > 1 || (root.fileChoices && root.fileChoices.files && root.fileChoices.files.hasNextPage)
                            DesktopButton {
                                text: "Previous"
                                size: "sm"
                                variant: "outline"
                                enabled: root.filesPage > 1 && !root.filesLoading && !root.assignmentBusy
                                onClicked: root.loadFiles(root.filesPage - 1)
                            }
                            DesktopText {
                                text: "Page " + root.filesPage
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                            DesktopButton {
                                text: "Next"
                                size: "sm"
                                variant: "outline"
                                enabled: root.fileChoices && root.fileChoices.files && root.fileChoices.files.hasNextPage
                                    && !root.filesLoading && !root.assignmentBusy
                                onClicked: root.loadFiles(root.filesPage + 1)
                            }
                        }
                    }

                    Rectangle {
                        width: parent.width
                        height: 1
                        color: DesktopTheme.color.border
                        visible: root.selectedFile !== null
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.selectedFile !== null

                        DesktopText {
                            width: parent.width
                            text: root.selectedFile ? "Assign " + String(root.selectedFile.path || "") : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WrapAnywhere
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.assignmentError.length > 0
                            text: root.assignmentError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopComboBox {
                            objectName: "videoMatchAssignmentKindCombo"
                            width: parent.width
                            label: "Assign as"
                            options: {
                                const items = [];
                                if (root.ownerKind() === "series") items.push({ label: "Episodes", value: "episodes" });
                                const extras = ["behind_the_scenes", "deleted_scene", "featurette", "interview", "scene",
                                    "short", "trailer", "clip", "sample", "theme_music", "backdrop", "other"];
                                for (let i = 0; i < extras.length; ++i) {
                                    items.push({ label: root.extraKindLabel(extras[i]), value: extras[i] });
                                }
                                return items;
                            }
                            value: root.assignmentKind
                            placeholderText: "Choose an assignment"
                            enabled: !root.assignmentBusy
                            onOptionSelected: function(optionValue) {
                                root.assignmentKind = optionValue;
                                root.assignmentError = "";
                                if (root.assignmentKind === "episodes" && root.ownerKind() === "series") root.loadEpisodes(1);
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6
                            visible: root.ownerKind() === "series" && root.assignmentKind === "episodes"

                            DesktopText {
                                width: parent.width
                                text: root.selectedEpisodes.length + " episodes selected. Selections stay when changing pages."
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopText {
                                width: parent.width
                                visible: root.episodesLoading
                                text: "Loading episodes…"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopButton {
                                visible: !root.episodesLoading && root.episodeChoices === null && root.assignmentError.length > 0
                                text: "Retry episodes"
                                size: "sm"
                                variant: "outline"
                                onClicked: root.loadEpisodes(root.episodesPage)
                            }

                            DesktopText {
                                width: parent.width
                                visible: !root.episodesLoading && root.episodeChoices !== null
                                    && root.episodeChoices.episodes !== null
                                    && root.episodeChoices.episodes.items.length === 0
                                text: "No episodes are available for assignment."
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: root.episodeChoices && root.episodeChoices.episodes ? root.episodeChoices.episodes.items : []
                                delegate: DesktopCheckBox {
                                    readonly property var episodeEntry: modelData
                                    width: parent.width
                                    text: root.episodeLabel(episodeEntry)
                                    checked: root.episodeSelected(episodeEntry.publicId)
                                    enabled: !root.assignmentBusy
                                    onToggled: function(checked) { root.toggleEpisode(episodeEntry.publicId, checked) }
                                }
                            }

                            Row {
                                spacing: 8
                                visible: root.episodesPage > 1 || (root.episodeChoices && root.episodeChoices.episodes
                                    && root.episodeChoices.episodes.hasNextPage)
                                DesktopButton {
                                    text: "Previous"
                                    size: "sm"
                                    variant: "outline"
                                    enabled: root.episodesPage > 1 && !root.episodesLoading && !root.assignmentBusy
                                    onClicked: root.loadEpisodes(root.episodesPage - 1)
                                }
                                DesktopText {
                                    text: "Page " + root.episodesPage
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                                DesktopButton {
                                    text: "Next"
                                    size: "sm"
                                    variant: "outline"
                                    enabled: root.episodeChoices && root.episodeChoices.episodes
                                        && root.episodeChoices.episodes.hasNextPage
                                        && !root.episodesLoading && !root.assignmentBusy
                                    onClicked: root.loadEpisodes(root.episodesPage + 1)
                                }
                            }
                        }

                        Row {
                            spacing: 8

                            DesktopButton {
                                objectName: "videoMatchCancelAssignmentButton"
                                text: "Cancel assignment"
                                size: "sm"
                                variant: "outline"
                                enabled: !root.assignmentBusy
                                onClicked: root.closeAssignment()
                            }

                            DesktopButton {
                                objectName: "videoMatchSaveAssignmentButton"
                                text: root.assignmentBusy ? "Saving…" : "Save assignment"
                                size: "sm"
                                variant: "primary"
                                enabled: !root.assignmentBusy && root.assignmentKind.length > 0
                                    && !(root.assignmentKind === "episodes" && (root.ownerKind() !== "series"
                                        || root.selectedEpisodes.length === 0 || root.episodesLoading
                                        || root.episodeChoices === null))
                                onClicked: root.saveAssignment()
                            }
                        }
                    }
                }
            }
        }
    }
}
