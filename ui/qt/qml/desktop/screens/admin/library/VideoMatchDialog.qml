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
    returnAccepts: false

    property var client: null
    /** A row of `videoMatches.reviews`. */
    property var review: null
    /** Counts the reviews opened: an answer to a step of an earlier one is dropped. */
    property int opening: 0

    /** `search`, `ordering` for a series, or `files`. */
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
    property string orderingError: ""
    readonly property bool orderingOffered: root.orderingChoices !== null
        && root.orderingChoices.orderings.some(ordering => ordering.id === root.orderedSelection)

    readonly property var fileChoices: filesRead.value
    readonly property bool filesLoading: filesRead.loading
    property int filesPage: 1

    property var selectedFile: null
    /** `episodes` or a kind of extra. */
    property string assignmentKind: ""
    property var selectedEpisodes: []
    readonly property var episodeChoices: episodesRead.value
    readonly property bool episodesLoading: episodesRead.loading
    readonly property bool episodesShown: root.episodeChoices !== null && !root.episodesLoading
    property int episodesPage: 1
    property bool assignmentBusy: false
    property string assignmentError: ""

    readonly property bool ofSeries: root.review !== null && root.review.ownerKind === "series"
    readonly property var owner: root.review === null ? ({}) : { kind: root.review.ownerKind, publicId: root.review.ownerPublicId }
    /** The file being assigned, or the one that the review is about. */
    readonly property string shownFileId: root.selectedFile ? String(root.selectedFile.publicId)
        : root.review && root.review.kind === "file" ? String(root.review.publicId) : ""
    readonly property bool busy: root.applyBusy || root.orderingBusy || root.assignmentBusy

    ClientActions { id: actions; client: root.client }
    ClientWatch { id: wordsWatch; client: root.client; name: "videoMatches.words" }
    ClientRead {
        id: filesRead
        client: root.client
        name: "videoMatches.files"
        active: root.visible && root.step === "files"
        parameters: Object.assign({ page: root.filesPage }, root.owner)
        held: root.busy
    }
    ClientRead {
        id: episodesRead
        client: root.client
        name: "videoMatches.episodes"
        active: filesRead.active && root.selectedFile !== null && root.ofSeries && root.assignmentKind === "episodes"
        parameters: Object.assign({ page: root.episodesPage }, root.owner)
        held: root.busy
    }
    DesktopRowModel { id: fileRows; items: root.fileChoices && root.fileChoices.files ? root.fileChoices.files.items : [] }
    DesktopRowModel { id: episodeRows; items: root.episodeChoices && root.episodeChoices.episodes ? root.episodeChoices.episodes.items : [] }

    function openWith(review) {
        ++root.opening;
        root.review = review;
        root.query = String(review.title || "");
        root.candidates = null;
        root.candidatesLoading = false;
        root.applyBusy = false;
        root.orderingChoices = null;
        root.orderedSelection = "";
        root.orderingBusy = false;
        root.assignmentBusy = false;
        root.showStep(review.kind === "file" ? "files" : "search");
        root.open();
    }

    function showStep(step) {
        if (step === root.step) filesRead.retry();
        root.step = step;
        root.errorText = "";
        root.notice = "";
        root.filesPage = 1;
        root.closeAssignment();
        if (step === "ordering") root.loadOrderings();
    }

    function changeStep(step) {
        if (!root.busy) root.showStep(step);
    }

    /** Calls an operation on the reviewed title. */
    function ask(name, parameters, done) {
        const opening = root.opening;
        actions.call(name, Object.assign({}, root.owner, parameters), result => { if (opening === root.opening) done(result); });
    }

    function searchCandidates() {
        if (root.candidatesLoading || root.applyBusy) return;
        root.candidatesLoading = true;
        root.errorText = "";
        root.ask("videoMatches.search", { title: root.query }, result => {
            root.candidatesLoading = false;
            root.candidates = result.value;
            root.errorText = result.error;
        });
    }

    function applyCandidate(provider, candidateId) {
        if (root.applyBusy || root.candidatesLoading) return;
        root.applyBusy = true;
        root.errorText = "";
        root.ask("videoMatches.apply", { provider: provider, candidateId: candidateId }, result => {
            root.applyBusy = false;
            if (!result.ok) {
                root.errorText = result.error;
                return;
            }
            root.showStep(root.ofSeries ? "ordering" : "files");
            root.notice = root.ofSeries ? "Match applied. Review its ordering and file assignments."
                : "Match applied. Review its file assignments.";
        });
    }

    function loadOrderings() {
        root.orderingLoading = true;
        root.orderingError = "";
        root.ask("videoMatches.orderings", {}, result => {
            root.orderingLoading = false;
            root.orderingChoices = result.value;
            root.orderingError = result.error;
            root.orderedSelection = result.ok ? result.value.current : "";
        });
    }

    function saveOrdering() {
        if (root.orderingBusy || root.review === null) return;
        root.orderingBusy = true;
        root.orderingError = "";
        root.notice = "";
        root.ask("videoMatches.setOrdering", { ordering: root.orderingOffered ? root.orderedSelection : "" }, result => {
            root.orderingBusy = false;
            root.orderingError = result.error;
            if (result.ok) root.notice = "Ordering saved.";
        });
    }

    function loadFiles(page) {
        root.filesPage = Math.max(1, page);
    }

    function selectFile(file) {
        if (!file || root.assignmentBusy) return;
        root.closeAssignment();
        root.notice = "";
        root.selectedEpisodes = file.episodePublicIds || [];
        root.assignmentKind = file.extraKind || (root.ofSeries ? "episodes" : "");
        root.selectedFile = file;
    }

    function closeAssignment() {
        root.selectedFile = null;
        root.assignmentKind = "";
        root.selectedEpisodes = [];
        root.assignmentError = "";
        root.episodesPage = 1;
    }

    function loadEpisodes(page) {
        root.episodesPage = Math.max(1, page);
    }

    function episodeSelected(publicId) {
        return root.selectedEpisodes.includes(publicId);
    }

    function toggleEpisode(publicId, checked) {
        const others = root.selectedEpisodes.filter(id => id !== publicId);
        root.selectedEpisodes = checked ? others.concat([publicId]) : others;
    }

    function saveAssignment() {
        if (root.assignmentBusy || !root.selectedFile) return;
        root.assignmentBusy = true;
        root.assignmentError = "";
        root.notice = "";
        root.ask("videoMatches.assignFile", {
            fileId: root.selectedFile.publicId, ownerKind: root.owner.kind, assignment: root.assignmentKind,
            episodePublicIds: root.selectedEpisodes, episodesShown: root.episodesShown
        }, result => {
            root.assignmentBusy = false;
            if (!result.ok) {
                root.assignmentError = result.error;
                return;
            }
            root.closeAssignment();
            root.notice = "File assignment saved.";
            filesRead.refresh();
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
                    heading: true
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

                DesktopErrorText {
                    width: parent.width
                    visible: text.length > 0
                    text: root.errorText.length > 0 ? root.errorText : filesRead.errorMessage
                }

                Row {
                    spacing: 6

                    DesktopButton {
                        objectName: "videoMatchSearchStepButton"
                        text: "Search"
                        size: "sm"
                        variant: "ghost"
                        twoState: true
                        checked: root.step === "search"
                        enabled: !root.busy
                        onClicked: root.changeStep("search")
                    }

                    DesktopButton {
                        visible: root.ofSeries
                        objectName: "videoMatchOrderingStepButton"
                        text: "Ordering"
                        size: "sm"
                        variant: "ghost"
                        twoState: true
                        checked: root.step === "ordering"
                        enabled: !root.busy
                        onClicked: root.changeStep("ordering")
                    }

                    DesktopButton {
                        objectName: "videoMatchFilesStepButton"
                        text: "Files"
                        size: "sm"
                        variant: "ghost"
                        twoState: true
                        checked: root.step === "files"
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
                            onAccepted: if (searchButton.enabled) root.searchCandidates()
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
                        text: root.ofSeries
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

                    Column {
                        width: parent.width
                        spacing: 8

                        ArrowGroup {}

                        Repeater {
                            model: root.candidates ? root.candidates.providers : []
                            delegate: Column {
                                id: providerDelegate
                                readonly property var providerEntry: modelData
                                width: parent.width
                                spacing: 6

                                DesktopText {
                                    text: providerEntry.label
                                    heading: true
                                    typeRole: DesktopTheme.text.body
                                    color: DesktopTheme.color.foreground
                                }

                                DesktopErrorText {
                                    width: parent.width
                                    visible: text.length > 0
                                    text: providerEntry.problem || ""
                                }

                                DesktopText {
                                    width: parent.width
                                    visible: !providerEntry.problem && providerEntry.candidates.length === 0
                                    text: "No matching titles found."
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.mutedForeground
                                }

                                Repeater {
                                    model: providerDelegate.providerEntry.candidates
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
                                                text: modelData.text
                                                typeRole: DesktopTheme.text.bodySm
                                                color: DesktopTheme.color.foreground
                                                elide: Text.ElideRight
                                            }

                                            DesktopButton {
                                                id: applyButton
                                                objectName: "videoMatchApplyCandidateButton-" + String(modelData.id || "")
                                                text: root.applyBusy ? "Applying…" : "Apply match"
                                                Accessible.name: text + ": " + modelData.text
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

                    DesktopErrorText {
                        width: parent.width
                        text: root.orderingError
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

                        DesktopErrorText {
                            width: parent.width
                            visible: text.length > 0
                            text: root.orderingChoices && root.orderingChoices.problem ? root.orderingChoices.problem : ""
                        }

                        DesktopComboBox {
                            objectName: "videoMatchOrderingCombo"
                            width: parent.width
                            label: "Episode ordering"
                            options: root.orderingChoices === null ? []
                                : root.orderingChoices.orderings.map(ordering => ({ label: ordering.label, value: ordering.id }))
                            value: root.orderedSelection
                            placeholderText: "Choose an ordering"
                            enabled: !root.orderingBusy && !root.orderingLoading
                            onOptionSelected: function(optionValue) { root.orderedSelection = optionValue }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.orderingChoices !== null && root.orderingChoices.current.length > 0
                                && !root.orderingOffered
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
                            enabled: !root.orderingBusy && !root.orderingLoading && root.orderingOffered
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
                        visible: !root.filesLoading && filesRead.errorMessage.length > 0
                        text: "Retry files"
                        size: "sm"
                        variant: "outline"
                        onClicked: filesRead.retry()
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

                        Column {
                            width: parent.width
                            spacing: 8

                            ArrowGroup {}

                            Repeater {
                                model: fileRows
                                delegate: Rectangle {
                                    readonly property var fileEntry: JSON.parse(model.json)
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
                                            text: fileEntry.publicId === root.shownFileId ? "Edit assignment" : "Assign"
                                            Accessible.name: text + ": " + String(fileEntry.path || "")
                                            size: "sm"
                                            variant: "outline"
                                            enabled: !root.assignmentBusy
                                            onClicked: root.selectFile(fileEntry)
                                        }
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

                        DesktopErrorText {
                            width: parent.width
                            visible: text.length > 0
                            text: root.assignmentError.length > 0 ? root.assignmentError : episodesRead.errorMessage
                        }

                        DesktopComboBox {
                            objectName: "videoMatchAssignmentKindCombo"
                            width: parent.width
                            label: "Assign as"
                            options: {
                                const extraKinds = wordsWatch.state ? wordsWatch.state.extraKinds : [];
                                return (root.ofSeries ? [{ label: "Episodes", value: "episodes" }] : []).concat(extraKinds);
                            }
                            value: root.assignmentKind
                            placeholderText: "Choose an assignment"
                            enabled: !root.assignmentBusy
                            onOptionSelected: function(optionValue) {
                                root.assignmentKind = optionValue;
                                root.assignmentError = "";
                                root.episodesPage = 1;
                            }
                        }

                        Column {
                            width: parent.width
                            spacing: 6
                            visible: root.ofSeries && root.assignmentKind === "episodes"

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
                                visible: !root.episodesLoading && episodesRead.errorMessage.length > 0
                                text: "Retry episodes"
                                size: "sm"
                                variant: "outline"
                                onClicked: episodesRead.retry()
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

                            Column {
                                width: parent.width
                                spacing: 6

                                ArrowGroup {}

                                Repeater {
                                    model: episodeRows
                                    delegate: DesktopCheckBox {
                                        readonly property var episodeEntry: JSON.parse(model.json)
                                        width: parent.width
                                        text: episodeEntry.label
                                        checked: root.episodeSelected(episodeEntry.publicId)
                                        enabled: !root.assignmentBusy
                                        onToggled: function(checked) { root.toggleEpisode(episodeEntry.publicId, checked) }
                                    }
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
                                    && !(root.assignmentKind === "episodes" && (!root.ofSeries
                                        || root.selectedEpisodes.length === 0 || !root.episodesShown))
                                onClicked: root.saveAssignment()
                            }
                        }
                    }
                }
            }
        }
    }
}
