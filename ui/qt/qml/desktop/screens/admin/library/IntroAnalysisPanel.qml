import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../security"

/** TV intro analysis settings and per-season placement correction panel. */
FocusScope {
    id: root
    property var client: null
    property var auth: null
    /** The TV library whose intros are looked for, or empty. */
    property string libraryId: ""

    /** The library whose intros are shown, empty while the panel is hidden. */
    readonly property string shownLibrary: root.isAdmin ? root.libraryId : ""
    /** The settings that were saved here, as the server answered, until they are read again. */
    property var savedSettings: null
    readonly property var settings: root.savedSettings !== null ? root.savedSettings : settingsRead.value
    readonly property bool loading: settingsRead.loading
    readonly property string errorText: settingsRead.errorMessage
    property bool saving: false
    property string saveError: ""
    property string selectedSeasonId: ""
    readonly property var episodes: seasonRead.loading ? [] : seasonRead.rows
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
    /** Why the entered times cannot be saved. */
    property string correctionProblem: ""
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

    function seasonOptions() {
        const seasons = root.settings && root.settings.seasons ? root.settings.seasons : [];
        return seasons.map(season => ({ label: season.label, value: season.seasonId }));
    }

    ClientRead {
        id: settingsRead
        client: root.client
        active: root.shownLibrary.length > 0
        name: "intros.settings"
        parameters: ({ libraryId: root.shownLibrary })
        held: root.saving
        onChanged: root.savedSettings = null
    }
    ClientRead {
        id: seasonRead
        client: root.client
        active: root.shownLibrary.length > 0 && root.selectedSeasonId.length > 0
        name: "intros.season"
        parameters: ({ libraryId: root.shownLibrary, seasonId: root.selectedSeasonId })
        held: root.correctBusy
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: placementRows; items: root.episodes; keyField: "key" }

    function chooseDefaultSeason() {
        const seasons = root.settings && root.settings.seasons ? root.settings.seasons : [];
        if (seasons.some(season => season.seasonId === root.selectedSeasonId)) return;
        root.selectedSeasonId = seasons.length > 0 ? seasons[0].seasonId : "";
    }

    function selectSeason(seasonId) {
        if (root.selectedSeasonId === seasonId) return;
        root.selectedSeasonId = String(seasonId);
        root.analyzeNotice = "";
        root.analyzeError = "";
    }

    function setEnabled(enabled) {
        if (root.saving) return;
        root.saving = true;
        root.saveError = "";
        actions.call("intros.setEnabled", { libraryId: root.shownLibrary, enabled: enabled }, function(answer) {
            root.saving = false;
            if (!answer.ok) {
                root.saveError = answer.error;
                return;
            }
            root.savedSettings = answer.value;
            seasonRead.refresh();
        });
    }

    function analyzeSeason() {
        if (root.analyzing || !root.settings || root.settings.enabled !== true) return;
        root.analyzing = true;
        root.analyzeNotice = "";
        root.analyzeError = "";
        actions.call("intros.analyze", { libraryId: root.shownLibrary, seasonId: root.selectedSeasonId }, function(answer) {
            root.analyzing = false;
            if (!answer.ok) {
                root.analyzeError = answer.error;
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

    function openCorrection(placement) {
        if (!placement) return;
        root.showSaved(placement);
        root.placementGone = false;
        root.correctBusy = false;
        root.correctError = "";
        root.checkCorrection();
        correctionDialog.open();
    }

    function correction() {
        return { noIntro: root.editNoIntro, startSeconds: root.editStart, endSeconds: root.editEnd };
    }

    function checkCorrection() {
        actions.call("intros.checkCorrection", root.correction(), answer => root.correctionProblem = answer.error);
    }

    function correctionValid() { return root.correctionProblem.length === 0; }

    /** After a refusal the form shows what the server has now, so the next save starts from it. */
    function submitCorrection() {
        const placement = root.selectedPlacement;
        if (!placement) return;
        actions.run(correctionDialog, "correct", "intros.correct", Object.assign({
            libraryId: root.shownLibrary, seasonId: root.selectedSeasonId, episodeId: placement.episodeId, placementId: placement.placementId
        }, root.correction()), function(result) {
            seasonRead.refresh();
            if (result.saved) {
                root.noticeText = result.message;
                return;
            }
            root.correctError = result.message;
            root.placementGone = result.gone;
            if (result.intro) root.showSaved(result.intro);
            actions.reopen(correctionDialog);
        });
    }

    onSettingsChanged: root.chooseDefaultSeason()
    onEditNoIntroChanged: root.checkCorrection()
    onEditStartChanged: root.checkCorrection()
    onEditEndChanged: root.checkCorrection()
    onShownLibraryChanged: {
        root.selectedSeasonId = "";
        root.savedSettings = null;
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
                    onClicked: settingsRead.retry()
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
                            onClicked: seasonRead.retry()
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
                                        text: placement.title
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: placement.statusText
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
                    text: root.selectedPlacement ? root.selectedPlacement.statusText : ""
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
                    text: root.correctionProblem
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
