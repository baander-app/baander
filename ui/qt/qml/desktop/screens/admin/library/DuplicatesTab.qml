import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../ops"

/** Duplicates tab: groups of albums that look alike, of a library or of one album, and merging them. */
FocusScope {
    id: root
    property var api: null
    property var auth: null
    /** Shows only the groups of this album. */
    property string albumId: ""

    property bool completed: false
    property string selectedLibraryId: ""
    property string noticeText: ""

    readonly property var libraries: librariesRead.rows
    readonly property bool librariesLoading: librariesRead.loading
    readonly property string librariesError: librariesRead.errorMessage
    readonly property var groups: groupsRead.rows
    readonly property bool loading: groupsRead.loading
    readonly property string errorText: groupsRead.errorMessage

    property alias librarySelector: librarySelector
    property alias groupRepeater: groupRepeater
    property alias mergeDialog: mergeDialog
    property alias duplicatesErrorState: duplicatesErrorState
    property alias duplicatesEmptyState: duplicatesEmptyState

    readonly property int totalDuplicates: root.groups.length
    readonly property int totalAlbumsAffected: root.groups.reduce((sum, group) => sum + Number(group.albumCount || 0), 0)
    readonly property bool ready: !root.loading && !root.librariesLoading && root.errorText.length === 0
        && root.librariesError.length === 0

    /** Leave the album and show every group of the library. */
    signal showAllRequested()

    DesktopLiveRead {
        id: librariesRead
        api: root.api
        path: "/api/libraries"
        families: ["libraries"]
        failure: "Failed to load libraries."
        onChanged: if (root.selectedLibraryId.length === 0 && root.libraries.length > 0)
            root.selectLibrary(root.libraries[0].publicId)
    }
    DesktopLiveRead {
        id: groupsRead
        api: root.api
        families: ["admin-metadata"]
        held: mergeDialog.busy
        failure: "Failed to load duplicates."
    }
    DesktopRowModel {
        id: groupRows
        items: root.groups.map(group => Object.assign({ key: group.albumIds.join("-") }, group))
        keyField: "key"
    }

    function confidenceLabel(confidence) {
        if (confidence >= 0.95) return "Very High";
        if (confidence >= 0.85) return "High";
        if (confidence >= 0.75) return "Medium";
        return "Low";
    }

    function confidenceColor(confidence) {
        if (confidence >= 0.95) return DesktopTheme.color.success;
        return confidence >= 0.85 ? DesktopTheme.color.info : DesktopTheme.color.warning;
    }

    function selectLibrary(libraryId) {
        if (root.selectedLibraryId === libraryId) return;
        root.selectedLibraryId = String(libraryId);
        if (root.albumId.length === 0) root.loadGroups();
    }

    function loadGroups() {
        const all = root.selectedLibraryId.length > 0 ? "/api/admin/albums/duplicates" : "";
        groupsRead.path = root.albumId.length > 0 ? "/api/albums/" + encodeURIComponent(root.albumId) + "/duplicates" : all;
        groupsRead.query = root.albumId.length > 0 ? {} : { libraryId: root.selectedLibraryId };
        groupsRead.load();
    }

    onAlbumIdChanged: if (root.completed) root.loadGroups()

    Component.onCompleted: {
        root.completed = true;
        librariesRead.load();
        root.loadGroups();
    }

    Column {
        id: headerColumn
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        spacing: 10

        Flow {
            width: parent.width
            spacing: 8

            DesktopComboBox {
                id: librarySelector
                objectName: "duplicatesLibrarySelector"
                visible: root.albumId.length === 0
                width: 260
                options: root.libraries.map(library => ({ label: String(library.name || ""), value: String(library.publicId) }))
                value: root.selectedLibraryId
                placeholderText: root.librariesLoading ? "Loading..." : "Select library..."
                onOptionSelected: function(optionValue) { root.selectLibrary(optionValue) }
            }

            DesktopButton {
                objectName: "duplicatesShowAll"
                visible: root.albumId.length > 0
                text: "Show all duplicates"
                iconName: "chevron-left"
                size: "sm"
                variant: "secondary"
                onClicked: root.showAllRequested()
            }

            DesktopButton {
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "outline"
                enabled: !root.loading && groupsRead.path.length > 0
                onClicked: groupsRead.load()
            }
        }

        OpsNotice {
            width: parent.width
            text: root.librariesError
            kind: "error"
            actionText: "Retry"
            onActionActivated: librariesRead.load()
        }

        OpsNotice {
            width: parent.width
            text: root.noticeText
            kind: "success"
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
            visible: !root.loading && root.errorText.length > 0
            title: "Failed to load duplicates"
            message: root.errorText
            retryText: "Retry"
            onRetryRequested: groupsRead.load()
        }

        DesktopEmptyState {
            id: duplicatesEmptyState
            objectName: "duplicatesEmptyState"
            anchors.fill: parent
            visible: root.ready && root.libraries.length === 0
            title: "No libraries configured."
            description: "Add a library to check for duplicate albums."
        }

        DesktopScrollArea {
            anchors.fill: parent
            visible: root.ready && root.libraries.length > 0

            Column {
                width: parent.width
                spacing: 12
                topPadding: 4
                bottomPadding: 24

                GridLayout {
                    width: parent.width
                    columns: width >= 540 ? 3 : 1
                    columnSpacing: 10
                    rowSpacing: 10

                    OpsStatCard {
                        Layout.fillWidth: true
                        Layout.fillHeight: true
                        label: "Duplicate Groups"
                        value: String(root.totalDuplicates)
                    }
                    OpsStatCard {
                        Layout.fillWidth: true
                        Layout.fillHeight: true
                        label: "Albums Affected"
                        value: String(root.totalAlbumsAffected)
                        sub: root.totalDuplicates === 0 ? ""
                            : (root.totalDuplicates === 1 ? "In 1 group" : "Across " + root.totalDuplicates + " groups")
                    }
                    OpsStatCard {
                        Layout.fillWidth: true
                        Layout.fillHeight: true
                        label: "Status"
                        value: root.totalDuplicates === 0 ? "Clean" : "Action Needed"
                        accent: root.totalDuplicates === 0 ? "success" : "warning"
                        sub: root.totalDuplicates === 0 ? "No duplicates found" : "Review duplicates below"
                    }
                }

                DesktopText {
                    width: parent.width
                    text: root.totalDuplicates > 0 ? "Duplicate Groups" : "No duplicate albums found."
                    typeRole: root.totalDuplicates > 0 ? DesktopTheme.text.subtitle : DesktopTheme.text.body
                    color: root.totalDuplicates > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                    horizontalAlignment: root.totalDuplicates > 0 ? Text.AlignLeft : Text.AlignHCenter
                }

                Repeater {
                    id: groupRepeater
                    model: groupRows
                    delegate: Rectangle {
                        id: groupCard
                        readonly property var group: JSON.parse(model.json)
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
                            spacing: 10

                            RowLayout {
                                width: parent.width
                                spacing: 8

                                DesktopText {
                                    text: "Duplicate Group"
                                    typeRole: DesktopTheme.text.body
                                    color: DesktopTheme.color.foreground
                                }

                                DesktopText {
                                    objectName: "duplicateConfidence"
                                    text: root.confidenceLabel(groupCard.group.confidence)
                                        + " (" + Math.round(groupCard.group.confidence * 100) + "%)"
                                    typeRole: DesktopTheme.text.caption
                                    color: root.confidenceColor(groupCard.group.confidence)
                                }

                                Item { Layout.fillWidth: true; height: 1 }

                                DesktopButton {
                                    objectName: "duplicateGroupMerge"
                                    text: "Merge"
                                    size: "sm"
                                    variant: "outline"
                                    onClicked: mergeDialog.openFor(groupCard.group.albums)
                                }
                            }

                            Repeater {
                                model: groupCard.group.albums.length
                                delegate: Row {
                                    id: albumRow
                                    readonly property var album: groupCard.group.albums[index]
                                    width: groupColumn.width
                                    spacing: 10

                                    DesktopArtwork {
                                        objectName: "duplicateCover"
                                        width: 48
                                        height: 48
                                        iconName: "album"
                                        source: albumRow.album.coverImage ? "/api/images/" + albumRow.album.coverImage.publicId + "/file" : ""
                                    }

                                    Column {
                                        width: parent.width - 58
                                        anchors.verticalCenter: parent.verticalCenter
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: String(albumRow.album.title || "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: mergeDialog.describe(albumRow.album)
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

    MusicMergeAlbumsDialog {
        id: mergeDialog
        api: root.api
        onMerged: {
            root.noticeText = "The duplicate albums have been merged.";
            groupsRead.refresh();
        }
    }
}
