import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Duplicates tab: library selector, duplicate group cards and album merge. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var libraries: []
    property bool librariesLoading: false
    property string librariesError: ""
    property string selectedLibraryId: ""

    property var groups: []
    property bool loading: false
    property string errorText: ""
    property string noticeText: ""
    property string actionError: ""

    property var mergeGroup: null
    property string mergeTargetId: ""
    property bool mergeBusy: false
    property string mergeError: ""

    property alias librarySelector: librarySelector
    property alias groupRepeater: groupRepeater
    property alias mergeDialog: mergeDialog
    property alias duplicatesErrorState: duplicatesErrorState
    property alias duplicatesEmptyState: duplicatesEmptyState

    readonly property int totalDuplicates: groups ? groups.length : 0
    readonly property int totalAlbumsAffected: {
        let sum = 0;
        for (let i = 0; i < groups.length; ++i) sum += Number(groups[i].albumCount || 0);
        return sum;
    }

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function confidenceLabel(confidence) {
        if (confidence >= 0.95) return "Very High";
        if (confidence >= 0.85) return "High";
        if (confidence >= 0.75) return "Medium";
        return "Low";
    }

    function confidencePercent(confidence) {
        return Math.round(Number(confidence || 0) * 100) + "%";
    }

    function artistNames(album) {
        const artists = album && album.artists ? album.artists : [];
        const names = [];
        for (let i = 0; i < artists.length; ++i) {
            if (artists[i] && artists[i].name) names.push(String(artists[i].name));
        }
        return names.join(", ");
    }

    function loadLibraries() {
        if (!root.api) {
            root.librariesError = "Administrator API is not available.";
            root.librariesLoading = false;
            return;
        }
        root.librariesLoading = true;
        root.librariesError = "";
        root.api.get("/api/libraries", function(response) {
            root.librariesLoading = false;
            if (!response || !response.ok) {
                root.librariesError = root.apiError(response, "Failed to load libraries.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.libraries = Array.isArray(data) ? data : [];
            if (root.libraries.length > 0 && root.selectedLibraryId.length === 0) {
                root.selectedLibraryId = String(root.libraries[0].publicId);
                root.loadDuplicates();
            } else if (root.libraries.length === 0) {
                root.groups = [];
            }
        });
    }

    function selectLibrary(libraryId) {
        if (root.selectedLibraryId === libraryId) return;
        root.selectedLibraryId = String(libraryId);
        root.loadDuplicates();
    }

    function loadDuplicates() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        if (root.selectedLibraryId.length === 0) {
            root.groups = [];
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.actionError = "";
        root.api.getWithQuery("/api/admin/albums/duplicates", { libraryId: root.selectedLibraryId }, function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.errorText = root.apiError(response, "Failed to load duplicates.");
                root.groups = [];
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.groups = Array.isArray(data) ? data : [];
        });
    }

    function openMerge(group) {
        root.mergeGroup = group;
        root.mergeTargetId = "";
        root.mergeBusy = false;
        root.mergeError = "";
        mergeDialog.open();
    }

    function reopenMergeDialog() {
        Qt.callLater(function() { if (!root.mergeDialog.opened) root.mergeDialog.open(); });
    }

    function submitMerge() {
        if (root.mergeBusy || !root.mergeGroup) return;
        if (root.mergeTargetId.length === 0) {
            root.mergeError = "Select the album to keep.";
            root.reopenMergeDialog();
            return;
        }
        const albums = root.mergeGroup.albums ? root.mergeGroup.albums : [];
        let sourceId = "";
        for (let i = 0; i < albums.length; ++i) {
            if (String(albums[i].publicId) !== root.mergeTargetId) { sourceId = String(albums[i].publicId); break; }
        }
        if (sourceId.length === 0) {
            root.mergeError = "Choose a target album with a duplicate to merge.";
            root.reopenMergeDialog();
            return;
        }
        if (!root.api) {
            root.mergeError = "Administrator API is not available.";
            root.reopenMergeDialog();
            return;
        }
        root.mergeBusy = true;
        root.mergeError = "";
        root.api.post("/api/albums/merge", {
            targetPublicId: root.mergeTargetId,
            sourcePublicId: sourceId
        }, function(response) {
            root.mergeBusy = false;
            if (!response || !response.ok) {
                root.mergeError = root.apiError(response, "The duplicate albums could not be merged.");
                root.reopenMergeDialog();
                return;
            }
            mergeDialog.close();
            root.noticeText = "The duplicate albums have been merged.";
            root.actionError = "";
            root.loadDuplicates();
        });
    }

    Component.onCompleted: loadLibraries()

    Item {
        anchors.fill: parent

        Column {
            id: headerColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            spacing: 10

            Row {
                width: parent.width
                spacing: 8

                DesktopText {
                    text: "Library"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopComboBox {
                    id: librarySelector
                    objectName: "duplicatesLibrarySelector"
                    width: 260
                    options: {
                        const items = [];
                        for (let i = 0; i < root.libraries.length; ++i) {
                            items.push({ label: String(root.libraries[i].name || ""), value: String(root.libraries[i].publicId) });
                        }
                        return items;
                    }
                    value: root.selectedLibraryId
                    placeholderText: root.librariesLoading ? "Loading..." : "Select library..."
                    onOptionSelected: function(optionValue) { root.selectLibrary(optionValue) }
                }

                DesktopButton {
                    text: "Refresh"
                    size: "sm"
                    variant: "outline"
                    enabled: !root.loading && root.selectedLibraryId.length > 0
                    onClicked: root.loadDuplicates()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.librariesError.length > 0
                text: root.librariesError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopButton {
                visible: root.librariesError.length > 0
                text: "Retry libraries"
                size: "sm"
                variant: "outline"
                onClicked: root.loadLibraries()
            }

            DesktopText {
                width: parent.width
                visible: root.noticeText.length > 0
                text: root.noticeText
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.actionError.length > 0
                text: root.actionError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        Item {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.topMargin: headerColumn.height + 10
            anchors.bottom: parent.bottom

            DesktopSkeleton {
                visible: root.loading || root.librariesLoading
                width: parent.width
                height: 90
            }

            DesktopErrorState {
                id: duplicatesErrorState
                objectName: "duplicatesErrorState"
                anchors.fill: parent
                visible: !root.loading && root.librariesError.length === 0 && root.errorText.length > 0
                title: "Failed to load duplicates"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.loadDuplicates()
            }

            DesktopEmptyState {
                id: duplicatesEmptyState
                objectName: "duplicatesEmptyState"
                anchors.fill: parent
                visible: !root.loading && !root.librariesLoading && root.errorText.length === 0
                    && root.librariesError.length === 0 && root.libraries.length === 0
                title: "No libraries configured."
                description: "Add a library to check for duplicate albums."
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && !root.librariesLoading && root.errorText.length === 0
                    && root.librariesError.length === 0 && root.libraries.length > 0

                Column {
                    width: parent.width
                    spacing: 12
                    topPadding: 4
                    bottomPadding: 24

                    GridLayout {
                        width: parent.width
                        columns: width >= 480 ? 3 : 2
                        columnSpacing: 10
                        rowSpacing: 10

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 120
                            height: Math.max(74, statColumn1.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: statColumn1
                                x: 12
                                y: 10
                                width: parent.width - 24
                                spacing: 4
                                DesktopText { width: parent.width; text: "Duplicate Groups"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.totalDuplicates); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 120
                            height: Math.max(74, statColumn2.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: statColumn2
                                x: 12
                                y: 10
                                width: parent.width - 24
                                spacing: 4
                                DesktopText { width: parent.width; text: "Albums Affected"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText { width: parent.width; text: String(root.totalAlbumsAffected); typeRole: DesktopTheme.text.title; color: DesktopTheme.color.foreground; elide: Text.ElideRight }
                            }
                        }

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 120
                            height: Math.max(74, statColumn3.implicitHeight + 20)
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: statColumn3
                                x: 12
                                y: 10
                                width: parent.width - 24
                                spacing: 4
                                DesktopText { width: parent.width; text: "Status"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                                DesktopText {
                                    width: parent.width
                                    text: root.totalDuplicates === 0 ? "Clean" : "Action Needed"
                                    typeRole: DesktopTheme.text.title
                                    color: root.totalDuplicates === 0 ? DesktopTheme.color.success : DesktopTheme.color.warning
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }

                    DesktopText {
                        visible: root.totalDuplicates > 0
                        text: "Duplicate Groups"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    DesktopText {
                        visible: root.totalDuplicates === 0
                        width: parent.width
                        horizontalAlignment: Text.AlignHCenter
                        text: "No duplicate albums found."
                        typeRole: DesktopTheme.text.body
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        id: groupRepeater
                        model: root.groups
                        delegate: Rectangle {
                            readonly property var group: modelData
                            width: parent.width
                            height: groupColumn.implicitHeight + 28
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: groupColumn
                                x: 14
                                y: 14
                                width: parent.width - 28
                                spacing: 8

                                RowLayout {
                                    width: parent.width
                                    spacing: 8

                                    DesktopText {
                                        text: "Duplicate Group"
                                        typeRole: DesktopTheme.text.body
                                        color: DesktopTheme.color.foreground
                                    }

                                    DesktopText {
                                        text: root.confidenceLabel(group.confidence) + " (" + root.confidencePercent(group.confidence) + ")"
                                        typeRole: DesktopTheme.text.caption
                                        color: group.confidence >= 0.85 ? DesktopTheme.color.success : DesktopTheme.color.warning
                                    }

                                    Item { Layout.fillWidth: true; height: 1 }

                                    DesktopButton {
                                        text: "Merge"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openMerge(group)
                                    }
                                }

                                Repeater {
                                    model: group.albums ? group.albums : []
                                    delegate: Column {
                                        width: groupColumn.width
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: String(modelData.title || "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: {
                                                const parts = [];
                                                if (modelData.year) parts.push(String(modelData.year));
                                                const names = root.artistNames(modelData);
                                                if (names.length > 0) parts.push(names);
                                                if (modelData.label) parts.push(String(modelData.label));
                                                if (modelData.barcode) parts.push(String(modelData.barcode));
                                                return parts.join(" · ");
                                            }
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: mergeDialog
        objectName: "mergeAlbumsDialog"
        title: "Merge Duplicate Albums"
        message: "Choose which album to keep. The other album will be merged into it and then deleted."
        confirmText: root.mergeBusy ? "Merging..." : "Merge Albums"
        danger: false

        Binding {
            target: mergeDialog.confirmButton
            property: "enabled"
            value: !root.mergeBusy && root.mergeTargetId.length > 0
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.mergeError.length > 0
                    text: root.mergeError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    text: "Select target album:"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                Repeater {
                    model: root.mergeGroup && root.mergeGroup.albums ? root.mergeGroup.albums : []
                    delegate: Rectangle {
                        readonly property bool selected: root.mergeTargetId === String(modelData.publicId)
                        width: parent.width
                        height: targetRow.implicitHeight + 18
                        radius: DesktopTheme.radius.md
                        color: selected ? DesktopTheme.color.highlight : DesktopTheme.color.card
                        border.color: selected ? DesktopTheme.color.primary : DesktopTheme.color.border
                        border.width: 1

                        Row {
                            id: targetRow
                            x: 10
                            y: 9
                            width: parent.width - 20
                            spacing: 8

                            DesktopCheckBox {
                                checked: parent.parent.selected
                                text: ""
                                onToggled: function() { root.mergeTargetId = String(modelData.publicId) }
                            }

                            Column {
                                width: parent.width - 32
                                spacing: 2
                                DesktopText {
                                    width: parent.width
                                    text: String(modelData.title || "")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width
                                    text: {
                                        const parts = [];
                                        if (modelData.year) parts.push(String(modelData.year));
                                        const names = root.artistNames(modelData);
                                        if (names.length > 0) parts.push(names);
                                        return parts.join(" · ");
                                    }
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }

                        MouseArea {
                            anchors.fill: parent
                            onClicked: root.mergeTargetId = String(modelData.publicId)
                        }
                    }
                }
            }
        }

        onAccepted: root.submitMerge()
    }
}
