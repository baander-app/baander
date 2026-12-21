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

    property var settings: null
    property bool loading: false
    property string errorText: ""
    property bool saving: false
    property string saveError: ""
    property string selectedSeasonId: ""
    property var episodes: []
    property bool seasonLoading: false
    property string seasonError: ""
    property bool analyzing: false
    property string analyzeNotice: ""
    property string analyzeError: ""

    property var selectedPlacement: null
    property bool editNoIntro: false
    property string editStart: ""
    property string editEnd: ""
    property bool correctBusy: false
    property string correctError: ""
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

    visible: root.isAdmin && root.libraryType === "tv_show"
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

    function chooseDefaultSeason() {
        const seasons = root.settings && root.settings.seasons ? root.settings.seasons : [];
        if (seasons.length === 0) {
            root.selectedSeasonId = "";
            root.episodes = [];
            return;
        }
        let found = false;
        for (let i = 0; i < seasons.length; ++i) {
            if (String(seasons[i].seasonId) === root.selectedSeasonId) { found = true; break; }
        }
        if (!found) root.selectedSeasonId = String(seasons[0].seasonId);
    }

    function loadSettings() {
        if (!root.api) {
            root.errorText = "Could not load intro settings. Try again.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.get("/api/admin/library/" + encodeURIComponent(root.libraryId) + "/intro-analysis", function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.errorText = root.apiError(response, "Could not load intro settings. Try again.");
                return;
            }
            root.settings = response.data && response.data.data ? response.data.data : null;
            root.chooseDefaultSeason();
            if (root.selectedSeasonId.length > 0) root.loadSeason();
            else root.episodes = [];
        });
    }

    function loadSeason() {
        if (!root.api || root.selectedSeasonId.length === 0) return;
        root.seasonLoading = true;
        root.seasonError = "";
        const seasonId = root.selectedSeasonId;
        root.api.get("/api/admin/library/" + encodeURIComponent(root.libraryId)
            + "/season/" + encodeURIComponent(seasonId) + "/intro", function(response) {
            if (seasonId !== root.selectedSeasonId) return;
            root.seasonLoading = false;
            if (!response || !response.ok) {
                root.episodes = [];
                root.seasonError = root.apiError(response, "Could not load season intros. Use Refresh results to try again.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : {};
            root.episodes = Array.isArray(data.episodes) ? data.episodes : [];
        });
    }

    function selectSeason(seasonId) {
        if (root.selectedSeasonId === seasonId) return;
        root.selectedSeasonId = String(seasonId);
        root.analyzeNotice = "";
        root.analyzeError = "";
        root.loadSeason();
    }

    function setEnabled(enabled) {
        if (root.saving || !root.api) {
            if (root.settings) root.settings = { enabled: root.settings.enabled, seasons: root.settings.seasons };
            return;
        }
        root.saving = true;
        root.saveError = "";
        root.api.put("/api/admin/library/" + encodeURIComponent(root.libraryId) + "/intro-analysis", {
            enabled: enabled === true
        }, function(response) {
            root.saving = false;
            if (!response || !response.ok) {
                root.saveError = root.apiError(response, "Could not save the analysis setting. Try again.");
                if (root.settings) root.settings = { enabled: root.settings.enabled, seasons: root.settings.seasons };
                return;
            }
            root.settings = response.data && response.data.data ? response.data.data : root.settings;
            root.chooseDefaultSeason();
            if (root.selectedSeasonId.length > 0) root.loadSeason();
        });
    }

    function analyzeSeason() {
        if (root.analyzing || !root.settings || root.settings.enabled !== true || !root.api) return;
        root.analyzing = true;
        root.analyzeNotice = "";
        root.analyzeError = "";
        const seasonId = root.selectedSeasonId;
        root.api.post("/api/admin/library/" + encodeURIComponent(root.libraryId)
            + "/season/" + encodeURIComponent(seasonId) + "/intro/analyze", {}, function(response) {
            root.analyzing = false;
            if (!response || !response.ok) {
                root.analyzeError = root.apiError(response, "Could not queue season analysis. Try again.");
                return;
            }
            root.analyzeNotice = "Season analysis queued.";
            root.loadSeason();
        });
    }

    function openCorrection(placement) {
        if (!placement) return;
        root.selectedPlacement = placement;
        root.editNoIntro = placement.noIntro === true;
        root.editStart = placement.startSeconds !== null && placement.startSeconds !== undefined ? String(placement.startSeconds) : "";
        root.editEnd = placement.endSeconds !== null && placement.endSeconds !== undefined ? String(placement.endSeconds) : "";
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
        const path = "/api/admin/library/" + encodeURIComponent(root.libraryId)
            + "/season/" + encodeURIComponent(root.selectedSeasonId)
            + "/intro/" + encodeURIComponent(String(placement.episodeId))
            + "/placements/" + encodeURIComponent(String(placement.placementId));
        root.api.put(path, body, function(response) {
            root.correctBusy = false;
            if (!response || !response.ok) {
                root.correctError = root.apiError(response, "Could not save the intro. The saved values were reloaded; try again.");
                root.loadSeason();
                root.reopenCorrection();
                return;
            }
            correctionDialog.close();
            root.noticeText = "Intro updated.";
            root.loadSeason();
        });
    }

    function isShown() {
        return root.isAdmin && root.libraryType === "tv_show";
    }

    Component.onCompleted: if (root.isShown() && root.libraryId.length > 0) loadSettings()
    onLibraryIdChanged: if (root.isShown() && root.libraryId.length > 0) loadSettings()
    onLibraryTypeChanged: if (root.isShown() && root.libraryId.length > 0) loadSettings()
    onVisibleChanged: {
        if (root.visible && root.libraryId.length > 0 && root.settings === null && !root.loading) loadSettings();
    }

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
                    onToggled: function(checked) { root.setEnabled(checked) }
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
                        model: root.episodes
                        delegate: Rectangle {
                            readonly property var placement: modelData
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
            value: !root.correctBusy && (root.editNoIntro === true
                || (root.editStart.trim().length > 0 && root.editEnd.trim().length > 0
                    && isFinite(Number(root.editStart)) && isFinite(Number(root.editEnd))
                    && Number(root.editStart) >= 0 && Number(root.editEnd) > Number(root.editStart)))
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
