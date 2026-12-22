import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** TV intro analysis settings and per-season placement correction panel. */
FocusScope {
    id: root
    property var api: null
    property var auth: null
    property string libraryId: ""
    property string libraryType: ""

    /** The library whose intros are shown, empty while the panel is hidden. */
    readonly property string shownLibrary: root.isAdmin && root.libraryType === "tv_show" ? root.libraryId : ""
    readonly property var settings: settingsRead.value
    readonly property bool loading: settingsRead.loading
    readonly property string errorText: settingsRead.errorMessage
    property bool saving: false
    property string saveError: ""
    property string selectedSeasonId: ""
    readonly property var episodes: seasonRead.rows
    readonly property bool seasonLoading: seasonRead.loading
    readonly property string seasonError: seasonRead.errorMessage
    property bool analyzing: false
    property string analyzeNotice: ""
    property string analyzeError: ""

    property var selectedPlacement: null
    property bool editNoIntro: false
    property string editStart: ""
    property string editEnd: ""
    property bool correctBusy: false
    property string correctError: ""
    /** The edited file no longer belongs to the episode. */
    property bool placementGone: false
    property string noticeText: ""

    readonly property bool isAdmin: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_ADMIN" || String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    visible: root.shownLibrary.length > 0
    implicitWidth: 560
    implicitHeight: contentColumn.implicitHeight + 28

    property alias enabledSwitch: enabledSwitch
    property alias seasonCombo: seasonCombo
    property alias analyzeButton: analyzeButton
    property alias refreshSeasonButton: refreshSeasonButton
    property alias placementRepeater: placementRepeater
    property alias correctionDialog: correctionDialog

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function statusText(placement) {
        if (!placement) return "";
        if (placement.noIntro === true) return "No intro — manual decision";
        if (placement.startSeconds === null || placement.startSeconds === undefined
                || placement.endSeconds === null || placement.endSeconds === undefined) {
            return "No verified intro yet";
        }
        const source = placement.source === "manual" ? "Manual correction"
            : (placement.source === "chapter" ? "Chapter" : "Audio match");
        return String(placement.startSeconds) + "–" + String(placement.endSeconds) + " seconds · " + source;
    }

    function seasonOptions() {
        const items = [];
        const seasons = root.settings && root.settings.seasons ? root.settings.seasons : [];
        for (let i = 0; i < seasons.length; ++i) {
            items.push({
                label: String(seasons[i].seriesTitle || "") + " · Season " + String(seasons[i].seasonNumber),
                value: String(seasons[i].seasonId)
            });
        }
        return items;
    }

    // The analysis worker writes its results without announcing them. A hidden panel has nothing to sample.
    readonly property int sampleInterval: root.shownLibrary.length > 0 ? 5000 : 0

    DesktopLiveRead {
        id: settingsRead
        api: root.api
        families: ["catalog"]
        sampleInterval: root.sampleInterval
        held: root.saving
        failure: "Could not load intro settings. Try again."
        onChanged: root.chooseDefaultSeason()
    }
    DesktopLiveRead {
        id: seasonRead
        api: root.api
        rowsOf: value => value ? value.episodes : []
        families: ["catalog"]
        sampleInterval: root.sampleInterval
        held: root.correctBusy
        failure: "Could not load season intros. Use Refresh results to try again."
    }
    DesktopRowModel {
        id: placementRows
        items: root.episodes.map(placement => Object.assign({ key: placement.episodeId + ":" + placement.placementId }, placement))
        keyField: "key"
    }

    function libraryPath(name) {
        return "/api/admin/library/" + encodeURIComponent(root.shownLibrary) + "/" + name;
    }

    function seasonPath(season) { return root.libraryPath("season/" + encodeURIComponent(season) + "/intro"); }

    function chooseDefaultSeason() {
        const seasons = root.settings && root.settings.seasons ? root.settings.seasons : [];
        if (seasons.some(season => String(season.seasonId) === root.selectedSeasonId)) return;
        root.selectedSeasonId = seasons.length > 0 ? String(seasons[0].seasonId) : "";
        root.loadSeason();
    }

    function loadSettings() {
        root.selectedSeasonId = "";
        settingsRead.path = root.shownLibrary.length > 0 ? root.libraryPath("intro-analysis") : "";
        settingsRead.load();
    }

    function loadSeason() {
        seasonRead.path = root.selectedSeasonId.length > 0 ? root.seasonPath(root.selectedSeasonId) : "";
        seasonRead.load();
    }

    function selectSeason(seasonId) {
        if (root.selectedSeasonId === seasonId) return;
        root.selectedSeasonId = String(seasonId);
        root.analyzeNotice = "";
        root.analyzeError = "";
        root.loadSeason();
    }

    function setEnabled(enabled) {
        if (root.saving || !root.api) return;
        root.saving = true;
        root.saveError = "";
        root.api.put(root.libraryPath("intro-analysis"), {
            enabled: enabled === true
        }, function(response) {
            root.saving = false;
            if (!response || !response.ok) {
                root.saveError = root.apiError(response, "Could not save the analysis setting. Try again.");
                return;
            }
            if (response.data && response.data.data) settingsRead.show(response.data.data, settingsRead.meta);
            seasonRead.refresh();
        });
    }

    function analyzeSeason() {
        if (root.analyzing || !root.settings || root.settings.enabled !== true || !root.api) return;
        root.analyzing = true;
        root.analyzeNotice = "";
        root.analyzeError = "";
        const seasonId = root.selectedSeasonId;
        root.api.post(root.seasonPath(seasonId) + "/analyze", {}, function(response) {
            root.analyzing = false;
            if (!response || !response.ok) {
                root.analyzeError = root.apiError(response, "Could not queue season analysis. Try again.");
                return;
            }
            root.analyzeNotice = "Season analysis queued.";
            seasonRead.refresh();
        });
    }

    function showSaved(placement) {
        const text = value => value === null || value === undefined ? "" : String(value);
        root.selectedPlacement = placement;
        root.editNoIntro = placement.noIntro === true;
        root.editStart = text(placement.startSeconds);
        root.editEnd = text(placement.endSeconds);
    }

    /** After a refusal the form shows what the server has now, so the next save starts from it. */
    function restoreSaved(reason) {
        root.correctError = reason;
        seasonRead.fetch(answered => {
            const edited = root.selectedPlacement;
            const saved = root.episodes.find(placement => placement.placementId === edited.placementId && placement.episodeId === edited.episodeId);
            root.placementGone = answered && saved === undefined;
            if (!answered) root.correctError = reason + " The saved values could not be loaded.";
            else if (root.placementGone) root.correctError = "This episode is no longer linked to that file edition. Close the editor and refresh the season.";
            else root.showSaved(saved);
        });
    }

    function openCorrection(placement) {
        if (!placement) return;
        root.showSaved(placement);
        root.placementGone = false;
        root.correctBusy = false;
        root.correctError = "";
        correctionDialog.open();
    }

    function reopenCorrection() {
        Qt.callLater(function() { if (!correctionDialog.opened) correctionDialog.open(); });
    }

    function correctionValid() {
        if (root.editNoIntro) return true;
        if (root.editStart.trim().length === 0 || root.editEnd.trim().length === 0) return false;
        const startValue = Number(root.editStart);
        const endValue = Number(root.editEnd);
        return isFinite(startValue) && isFinite(endValue) && startValue >= 0 && endValue > startValue;
    }

    function submitCorrection() {
        if (root.correctBusy || !root.selectedPlacement) return;
        if (!root.correctionValid()) {
            root.correctError = "Enter an end after the start, or mark this edition as having no intro.";
            root.reopenCorrection();
            return;
        }
        if (!root.api) {
            root.correctError = "Administrator API is not available.";
            root.reopenCorrection();
            return;
        }
        const placement = root.selectedPlacement;
        const body = root.editNoIntro ? { noIntro: true }
            : { noIntro: false, startSeconds: Number(root.editStart), endSeconds: Number(root.editEnd) };
        root.correctBusy = true;
        root.correctError = "";
        const path = root.seasonPath(root.selectedSeasonId) + "/" + encodeURIComponent(String(placement.episodeId))
            + "/placements/" + encodeURIComponent(String(placement.placementId));
        root.api.put(path, body, function(response) {
            root.correctBusy = false;
            if (!response || !response.ok) {
                root.restoreSaved(root.apiError(response, "Could not save the intro. The saved values were reloaded; try again."));
                root.reopenCorrection();
                return;
            }
            correctionDialog.close();
            root.noticeText = "Intro updated.";
            seasonRead.refresh();
        });
    }

    onShownLibraryChanged: root.loadSettings()

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.color: DesktopTheme.color.border
        border.width: 1

        Column {
            id: contentColumn
            x: 14
            y: 14
            width: parent.width - 28
            spacing: 8

            DesktopText {
                text: "TV intros"
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Analysis finds intros in this library. Manual corrections apply to the selected file edition and survive future analysis."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                visible: root.loading
                text: "Loading intro settings…"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            RowLayout {
                width: parent.width
                spacing: 8
                visible: !root.loading && root.errorText.length > 0
                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    text: root.errorText
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
                DesktopButton {
                    Layout.alignment: Qt.AlignTop
                    text: "Retry intro settings"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.loadSettings()
                }
            }

            Column {
                width: parent.width
                spacing: 8
                visible: !root.loading && root.errorText.length === 0 && root.settings !== null

                DesktopSwitch {
                    id: enabledSwitch
                    objectName: "introEnabledSwitch"
                    text: "Analyze intros in this library"
                    checked: root.settings ? root.settings.enabled === true : false
                    enabled: !root.saving && root.settings !== null
                    onToggled: function(on) {
                        // The switch has set `checked` itself; it follows the server's answer again.
                        checked = Qt.binding(() => root.settings ? root.settings.enabled === true : false);
                        root.setEnabled(on);
                    }
                }

                DesktopText {
                    width: parent.width
                    text: "Enabling analysis queues existing seasons. Disabling it stops new analysis and keeps saved intros."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    visible: root.saving
                    text: "Saving analysis setting…"
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    width: parent.width
                    visible: root.saveError.length > 0
                    text: root.saveError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.settings && root.settings.seasons && root.settings.seasons.length === 0
                    text: "No seasons in this library."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.settings && root.settings.seasons && root.settings.seasons.length > 0

                    DesktopComboBox {
                        id: seasonCombo
                        objectName: "introSeasonCombo"
                        width: Math.min(360, parent.width)
                        label: "Season"
                        options: root.seasonOptions()
                        value: root.selectedSeasonId
                        onOptionSelected: function(optionValue) { root.selectSeason(optionValue) }
                    }

                    Flow {
                        width: parent.width
                        spacing: 8

                        DesktopButton {
                            id: analyzeButton
                            objectName: "introAnalyzeButton"
                            text: root.analyzing ? "Requesting analysis…" : "Analyze this season again"
                            size: "sm"
                            variant: "outline"
                            enabled: root.settings && root.settings.enabled === true && !root.analyzing
                                && root.selectedSeasonId.length > 0
                            onClicked: root.analyzeSeason()
                        }

                        DesktopButton {
                            id: refreshSeasonButton
                            objectName: "introRefreshButton"
                            text: "Refresh results"
                            size: "sm"
                            variant: "ghost"
                            enabled: !root.seasonLoading && root.selectedSeasonId.length > 0
                            onClicked: root.loadSeason()
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.settings && root.settings.enabled !== true
                        text: "Enable analysis to run this season again. You can still edit saved intros."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.analyzeNotice.length > 0
                        text: root.analyzeNotice
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.success
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.analyzeError.length > 0
                        text: root.analyzeError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.noticeText.length > 0
                        text: root.noticeText
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.success
                    }

                    DesktopText {
                        visible: root.seasonLoading
                        text: "Loading season intros…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: !root.seasonLoading && root.seasonError.length > 0
                        text: root.seasonError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: !root.seasonLoading && root.seasonError.length === 0 && root.episodes.length === 0
                        text: "No episode files in this season."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        id: placementRepeater
                        model: placementRows
                        delegate: Rectangle {
                            readonly property var placement: JSON.parse(model.json)
                            width: contentColumn.width
                            height: placementRow.implicitHeight + 16
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.background
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Row {
                                id: placementRow
                                x: 10
                                y: 8
                                width: parent.width - 20
                                spacing: 8

                                Column {
                                    width: parent.width - editIntroButton.width - 8
                                    spacing: 2

                                    DesktopText {
                                        width: parent.width
                                        text: "Episode " + String(placement.episodeNumber !== null && placement.episodeNumber !== undefined ? placement.episodeNumber : "?")
                                            + ": " + String(placement.episodeTitle || "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: root.statusText(placement)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: String(placement.filePath || "")
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideMiddle
                                    }
                                }

                                DesktopButton {
                                    id: editIntroButton
                                    objectName: "introEditButton-" + String(placement.episodeId || "") + "-" + String(placement.placementId || "")
                                    text: "Edit intro"
                                    size: "sm"
                                    variant: "outline"
                                    onClicked: root.openCorrection(placement)
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: correctionDialog
        objectName: "introCorrectionDialog"
        title: "Edit intro"
        message: "Changes apply only to this episode and file edition. They stay in place after analysis runs again."
        confirmText: root.correctBusy ? "Saving…" : "Save intro"
        danger: false

        Binding {
            target: correctionDialog.confirmButton
            property: "enabled"
            value: !root.correctBusy && !root.placementGone && root.correctionValid()
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    text: root.selectedPlacement ? String(root.selectedPlacement.episodeTitle || "") : ""
                    typeRole: DesktopTheme.text.body
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    text: root.selectedPlacement ? String(root.selectedPlacement.filePath || "") : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    text: root.selectedPlacement ? root.statusText(root.selectedPlacement) : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopCheckBox {
                    objectName: "introNoIntroCheck"
                    width: parent.width
                    text: "No intro in this edition"
                    checked: root.editNoIntro
                    enabled: !root.correctBusy
                    onToggled: function(checked) { root.editNoIntro = checked }
                }

                DesktopTextField {
                    objectName: "introStartField"
                    width: parent.width
                    label: "Start in file seconds"
                    text: root.editStart
                    enabled: !root.editNoIntro && !root.correctBusy
                    onTextChanged: if (text !== root.editStart) root.editStart = text
                }

                DesktopTextField {
                    objectName: "introEndField"
                    width: parent.width
                    label: "End in file seconds"
                    text: root.editEnd
                    enabled: !root.editNoIntro && !root.correctBusy
                    onTextChanged: if (text !== root.editEnd) root.editEnd = text
                }

                DesktopText {
                    width: parent.width
                    visible: !root.correctionValid()
                    text: "Enter an end after the start, or mark this edition as having no intro."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.warning
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.correctError.length > 0
                    text: root.correctError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }

        onAccepted: root.submitCorrection()
    }
}
