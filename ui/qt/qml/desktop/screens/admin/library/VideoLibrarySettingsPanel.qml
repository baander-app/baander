import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Video library matching settings: provider order and library re-match preview/confirmation. */
FocusScope {
    id: root
    property var api: null
    property var auth: null
    property string libraryId: ""
    property string libraryType: ""

    property var savedOrder: []
    property var order: []
    property bool loading: false
    property string orderError: ""
    property bool saving: false
    property string saveError: ""
    property string notice: ""
    property var providers: []
    property bool providersLoading: false
    property string providersError: ""

    property bool previewOpen: false
    property bool previewLoading: false
    property string previewError: ""
    property var previewData: null
    property bool force: false
    property bool rematchBusy: false
    property string rematchError: ""

    readonly property bool isAdmin: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_ADMIN" || String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }
    readonly property bool changed: root.order.join(",") !== root.savedOrder.join(",")
    readonly property bool busy: root.saving || root.rematchBusy

    visible: root.isAdmin && (root.libraryType === "movie" || root.libraryType === "tv_show")
    implicitWidth: 560
    implicitHeight: contentColumn.implicitHeight + 28

    property alias providerOrderRepeater: providerOrderRepeater
    property alias saveOrderButton: saveOrderButton
    property alias resetOrderButton: resetOrderButton
    property alias reviewRematchButton: reviewRematchButton
    property alias retryOrderButton: retryOrderButton
    property alias rematchDialog: rematchDialog

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function providerLabel(id) {
        if (id === "tmdb") return "TMDB";
        if (id === "tvdb") return "TheTVDB";
        if (id === "local") return "Local files";
        return String(id);
    }

    function providerStatus(id) {
        if (id === "local") return "Available";
        for (let i = 0; i < root.providers.length; ++i) {
            if (root.providers[i].id === id) {
                const provider = root.providers[i];
                if (provider.enabled !== true) return "Disabled on this server";
                if (provider.configured !== true) return "Key not configured";
                return "Available";
            }
        }
        if (root.providersLoading) return "Loading status…";
        return "Status unavailable";
    }

    function loadOrder() {
        if (!root.api) {
            root.orderError = "Could not load the provider order.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.orderError = "";
        root.api.get("/api/admin/video-matches/libraries/" + encodeURIComponent(root.libraryId) + "/provider-order", function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.orderError = root.apiError(response, "Could not load the provider order.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            const list = data && Array.isArray(data.providers) ? data.providers.slice() : [];
            root.savedOrder = list;
            root.order = list.slice();
        });
    }

    function loadProviders() {
        if (!root.api) {
            root.providersError = "Provider status is unavailable.";
            root.providersLoading = false;
            return;
        }
        root.providersLoading = true;
        root.providersError = "";
        root.api.get("/api/admin/metadata/providers", function(response) {
            root.providersLoading = false;
            if (!response || !response.ok) {
                root.providers = [];
                root.providersError = root.apiError(response, "Provider status is unavailable.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.providers = Array.isArray(data) ? data : [];
        });
    }

    function reload() {
        loadOrder();
        loadProviders();
    }

    function move(index, direction) {
        if (root.busy) return;
        const destination = index + direction;
        if (index < 0 || index >= root.order.length || destination < 0 || destination >= root.order.length) return;
        const next = root.order.slice();
        const moved = next[index];
        next[index] = next[destination];
        next[destination] = moved;
        root.order = next;
        root.notice = "";
        root.saveError = "";
    }

    function saveOrder() {
        if (root.saving || root.rematchBusy || !root.api) return;
        if (!root.changed) return;
        root.saving = true;
        root.saveError = "";
        root.notice = "";
        root.api.put("/api/admin/video-matches/libraries/" + encodeURIComponent(root.libraryId) + "/provider-order", {
            providers: root.order.slice()
        }, function(response) {
            root.saving = false;
            if (!response || !response.ok) {
                root.saveError = root.apiError(response, "Could not save the provider order.");
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            const list = data && Array.isArray(data.providers) ? data.providers.slice() : root.order.slice();
            root.savedOrder = list;
            root.order = list.slice();
            root.notice = "Provider order saved.";
        });
    }

    function resetOrder() {
        root.order = root.savedOrder.slice();
        root.saveError = "";
        root.notice = "";
    }

    function openPreview() {
        if (root.busy || root.changed) return;
        root.previewOpen = true;
        root.previewData = null;
        root.previewError = "";
        root.rematchError = "";
        root.force = false;
        rematchDialog.open();
        loadPreview();
    }

    function loadPreview() {
        if (!root.api) {
            root.previewError = "Could not load the re-match preview.";
            root.previewLoading = false;
            return;
        }
        root.previewLoading = true;
        root.previewError = "";
        root.rematchError = "";
        root.api.get("/api/admin/video-matches/libraries/" + encodeURIComponent(root.libraryId) + "/rematch-preview", function(response) {
            root.previewLoading = false;
            if (!response || !response.ok) {
                root.previewData = null;
                root.previewError = root.apiError(response, "Could not load the re-match preview.");
                return;
            }
            root.previewData = response.data && response.data.data ? response.data.data : null;
        });
    }

    function reopenPreview() {
        Qt.callLater(function() { if (!rematchDialog.opened) rematchDialog.open(); });
    }

    function confirmRematch() {
        if (root.rematchBusy || !root.previewData) return;
        if (!root.api) {
            root.rematchError = "Could not request the library re-match.";
            root.reopenPreview();
            return;
        }
        root.rematchBusy = true;
        root.rematchError = "";
        root.api.post("/api/admin/video-matches/libraries/" + encodeURIComponent(root.libraryId) + "/rematch", {
            confirmed: true,
            force: root.force === true
        }, function(response) {
            root.rematchBusy = false;
            if (!response || !response.ok) {
                root.rematchError = root.apiError(response, "Could not request the library re-match.");
                root.reopenPreview();
                return;
            }
            const result = response.data && response.data.data ? response.data.data : {};
            rematchDialog.close();
            root.previewOpen = false;
            root.notice = "Re-match queued for " + Number(result.queued || 0) + " titles; "
                + Number(result.skipped || 0) + " titles kept.";
        });
    }

    function isShown() {
        return root.isAdmin && (root.libraryType === "movie" || root.libraryType === "tv_show");
    }

    Component.onCompleted: {
        if (root.isShown() && root.libraryId.length > 0) reload();
    }
    onLibraryIdChanged: if (root.isShown() && root.libraryId.length > 0) reload()
    onLibraryTypeChanged: if (root.isShown() && root.libraryId.length > 0) reload()
    onVisibleChanged: {
        if (root.visible && root.libraryId.length > 0 && root.savedOrder.length === 0 && !root.loading) reload();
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
                text: "Video matching"
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.cardForeground
            }

            DesktopText {
                width: parent.width
                text: "Providers are tried in this order. Disabled providers and providers without a key are skipped."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                visible: root.loading
                text: "Loading provider order…"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            RowLayout {
                width: parent.width
                spacing: 8
                visible: !root.loading && root.orderError.length > 0
                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    text: root.orderError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
                DesktopButton {
                    id: retryOrderButton
                    Layout.alignment: Qt.AlignTop
                    objectName: "videoOrderRetryButton"
                    text: "Retry provider order"
                    size: "sm"
                    variant: "outline"
                    onClicked: root.loadOrder()
                }
            }

            Column {
                width: parent.width
                spacing: 6
                visible: !root.loading && root.orderError.length === 0

                Repeater {
                    id: providerOrderRepeater
                    model: root.order
                    delegate: Rectangle {
                        readonly property var providerId: String(modelData)
                        width: contentColumn.width
                        height: providerRow.implicitHeight + 16
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.background
                        border.color: DesktopTheme.color.border
                        border.width: 1

                        Row {
                            id: providerRow
                            x: 10
                            y: 8
                            width: parent.width - 20
                            spacing: 8

                            Column {
                                width: parent.width - upButton.width - downButton.width - 16
                                spacing: 2

                                DesktopText {
                                    width: parent.width
                                    text: (index + 1) + ". " + root.providerLabel(providerId)
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    width: parent.width
                                    text: root.providerStatus(providerId)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }

                            DesktopButton {
                                id: upButton
                                objectName: "videoProviderUp-" + index
                                text: "Up"
                                iconName: "chevron-up"
                                size: "sm"
                                variant: "outline"
                                enabled: index > 0 && !root.busy
                                onClicked: root.move(index, -1)
                            }

                            DesktopButton {
                                id: downButton
                                objectName: "videoProviderDown-" + index
                                text: "Down"
                                iconName: "chevron-down"
                                size: "sm"
                                variant: "outline"
                                enabled: index < root.order.length - 1 && !root.busy
                                onClicked: root.move(index, 1)
                            }
                        }
                    }
                }

                Row {
                    spacing: 8

                    DesktopButton {
                        id: saveOrderButton
                        objectName: "videoOrderSaveButton"
                        text: root.saving ? "Saving…" : "Save provider order"
                        size: "sm"
                        variant: "primary"
                        enabled: root.changed && !root.busy
                        onClicked: root.saveOrder()
                    }

                    DesktopButton {
                        id: resetOrderButton
                        objectName: "videoOrderResetButton"
                        text: "Reset changes"
                        size: "sm"
                        variant: "outline"
                        enabled: root.changed && !root.busy
                        onClicked: root.resetOrder()
                    }
                }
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
                visible: root.providersError.length > 0
                text: "Provider status is unavailable. The saved order still includes every provider."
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

            DesktopButton {
                id: reviewRematchButton
                objectName: "videoReviewRematchButton"
                text: "Review library re-match"
                size: "sm"
                variant: "outline"
                enabled: !root.busy && !root.changed
                onClicked: root.openPreview()
            }

            DesktopText {
                width: parent.width
                visible: root.changed
                text: "Save or reset the provider order before re-matching."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
        }
    }

    DesktopDialog {
        id: rematchDialog
        objectName: "videoRematchDialog"
        title: "Re-match this library?"
        message: "Review the affected titles before requesting new matches."
        confirmText: root.rematchBusy ? "Requesting…" : "Confirm library re-match"
        danger: false

        Binding {
            target: rematchDialog.confirmButton
            property: "enabled"
            value: !root.rematchBusy && !root.previewLoading && root.previewError.length === 0
                && root.previewData !== null
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.previewLoading
                    text: "Loading re-match preview…"
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                RowLayout {
                    width: parent.width
                    spacing: 8
                    visible: !root.previewLoading && root.previewError.length > 0
                    DesktopText {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        text: root.previewError
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                    DesktopButton {
                        Layout.alignment: Qt.AlignTop
                        text: "Retry preview"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.loadPreview()
                    }
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: !root.previewLoading && root.previewError.length === 0 && root.previewData !== null

                    DesktopText {
                        width: parent.width
                        text: String(root.previewData ? root.previewData.totalTitles : 0) + " titles, including "
                            + String(root.previewData ? root.previewData.handMatchedTitles : 0) + " manually matched titles."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        text: String(root.previewData ? root.previewData.handAssignedFiles : 0)
                            + " files have manual assignments. Re-matched titles return their file assignments to review."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopCheckBox {
                        objectName: "videoRematchForceCheck"
                        width: parent.width
                        text: "Include manually matched titles"
                        checked: root.force
                        enabled: !root.rematchBusy
                        onToggled: function(checked) { root.force = checked }
                    }

                    DesktopText {
                        width: parent.width
                        text: "Manual title matches are kept unless this option is selected. Locked metadata fields remain locked."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: root.rematchError.length > 0
                    text: root.rematchError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }

        onAccepted: root.confirmRematch()
    }
}
