import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "../security"

/** Genres tab: list/tree view, create/edit/delete genres and attach or remove songs and albums. */
FocusScope {
    id: root
    property var client: null

    readonly property var genres: genresRead.rows
    readonly property bool loading: genresRead.loading
    readonly property string errorText: genresRead.errorMessage
    property string actionError: ""
    property string noticeText: ""
    property string viewMode: "list"

    property bool createOpen: false
    property var editTarget: null
    property string editName: ""
    property string editSlug: ""
    property string editParentId: ""
    property string editMbid: ""
    property bool editSlugEdited: false
    property bool dialogBusy: false
    property string dialogError: ""
    property bool editing: false

    property var deleteTarget: null
    property bool deleteBusy: false
    property string deleteError: ""
    property var manageTarget: null
    property string manageSongId: ""
    property string manageAlbumId: ""
    property string manageError: ""

    property alias genreList: genreList
    property alias createButton: createButton
    property alias genreDialog: genreDialog
    property alias deleteDialog: deleteDialog
    property alias manageDialog: manageDialog
    property alias listToggle: listToggle
    property alias treeToggle: treeToggle

    readonly property var entries: root.viewMode === "tree" ? root.genres.slice().sort((a, b) => a.treePlace - b.treePlace) : root.genres

    ClientRead {
        id: genresRead
        client: root.client
        name: "admin.genres"
        held: genreDialog.opened || deleteDialog.opened || root.dialogBusy || root.deleteBusy
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: genreRows; items: root.entries }

    function reload() { genresRead.retry(); }
    function setView(mode) { root.viewMode = mode; }

    function succeeded(notice) {
        root.noticeText = notice;
        root.actionError = "";
        genresRead.refresh();
    }

    function offerSlug(name) {
        actions.call("genres.slug", { name: name }, function(answer) {
            if (answer.ok) root.editSlug = answer.value.slug;
        });
    }

    function openCreate() {
        root.editing = false;
        root.editTarget = null;
        root.editName = "";
        root.editSlug = "";
        root.editParentId = "";
        root.editMbid = "";
        root.editSlugEdited = false;
        root.dialogError = "";
        root.dialogBusy = false;
        root.genreDialog.title = "Create Genre";
        root.genreDialog.confirmText = "Create";
        root.genreDialog.open();
    }

    function openEdit(genre) {
        if (!genre) return;
        root.editing = true;
        root.editTarget = genre;
        root.editName = String(genre.name || "");
        root.editSlug = String(genre.slug || "");
        root.editParentId = genre.parentId ? String(genre.parentId) : "";
        root.editMbid = genre.mbid ? String(genre.mbid) : "";
        root.editSlugEdited = true;
        root.dialogError = "";
        root.dialogBusy = false;
        root.genreDialog.title = "Edit Genre";
        root.genreDialog.confirmText = "Save";
        root.genreDialog.open();
    }

    function submitGenre() {
        const genre = { name: root.editName, slug: root.editSlug, parentId: root.editParentId, mbid: root.editMbid };
        if (root.editing && root.editTarget) {
            actions.run(root.genreDialog, "dialog", "genres.update", Object.assign({ genre: root.editTarget.slug }, genre),
                        () => root.succeeded("Genre updated."));
        } else {
            actions.run(root.genreDialog, "dialog", "genres.create", genre, () => root.succeeded("Genre created."));
        }
    }

    function openDelete(genre) {
        if (!genre) return;
        root.deleteTarget = genre;
        root.deleteError = "";
        root.deleteBusy = false;
        root.deleteDialog.title = "Delete Genre";
        root.deleteDialog.message = "Delete " + String(genre.name || "") + "? This cannot be undone.";
        root.deleteDialog.open();
    }

    function submitDelete() {
        if (!root.deleteTarget) return;
        actions.run(root.deleteDialog, "delete", "genres.delete", { slug: root.deleteTarget.slug }, () => root.succeeded("Genre deleted."));
    }

    function openManage(genre) {
        if (!genre) return;
        root.manageTarget = genre;
        root.manageSongId = "";
        root.manageAlbumId = "";
        root.manageError = "";
        root.noticeText = "";
        root.manageDialog.open();
    }

    function changeMembers(name, member, notice) {
        if (!root.manageTarget) return;
        root.manageError = "";
        actions.call(name, Object.assign({ slug: root.manageTarget.slug }, member), function(answer) {
            if (answer.ok) root.noticeText = notice;
            else root.manageError = answer.error;
        });
    }

    function addSong() { root.changeMembers("genres.addSong", { songId: root.manageSongId }, "Genre membership updated."); }
    function removeSong() { root.changeMembers("genres.removeSong", { songId: root.manageSongId }, "Genre membership removed."); }
    function addAlbum() { root.changeMembers("genres.addAlbum", { albumId: root.manageAlbumId }, "Genre membership updated."); }
    function removeAlbum() { root.changeMembers("genres.removeAlbum", { albumId: root.manageAlbumId }, "Genre membership removed."); }

    Item {
        anchors.fill: parent

        Column {
            id: headerColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            spacing: 8

            Item {
                width: parent.width
                height: actionRow.implicitHeight

                Row {
                    id: actionRow
                    anchors.right: parent.right
                    spacing: 8

                    Row {
                        spacing: 0
                        DesktopButton {
                            id: listToggle
                            objectName: "genresListViewButton"
                            text: "List"
                            size: "sm"
                            variant: "ghost"
                            twoState: true
                            checked: root.viewMode === "list"
                            onClicked: root.setView("list")
                        }
                        DesktopButton {
                            id: treeToggle
                            objectName: "genresTreeViewButton"
                            text: "Tree"
                            size: "sm"
                            variant: "ghost"
                            twoState: true
                            checked: root.viewMode === "tree"
                            onClicked: root.setView("tree")
                        }
                    }

                    DesktopButton {
                        id: createButton
                        objectName: "createGenreButton"
                        text: "Create Genre"
                        iconName: "plus"
                        size: "sm"
                        variant: "primary"
                        onClicked: root.openCreate()
                    }
                }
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
            anchors.topMargin: headerColumn.height + 8
            anchors.bottom: parent.bottom

            DesktopSkeleton {
                visible: root.loading
                width: parent.width
                height: 72
            }

            DesktopErrorState {
                objectName: "genresErrorState"
                anchors.fill: parent
                visible: !root.loading && root.errorText.length > 0
                title: "Failed to load genres"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                objectName: "genresEmptyState"
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.genres.length === 0
                title: "No genres yet"
                description: "Create one or run a genre sync."
                actionText: "Create Genre"
                onActionActivated: root.openCreate()
            }

            ListView {
                id: genreList
                objectName: "genresList"
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.genres.length > 0
                clip: true
                spacing: 4
                topMargin: 4
                bottomMargin: 24
                boundsBehavior: Flickable.StopAtBounds
                model: genreRows
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                delegate: Rectangle {
                    readonly property var entry: JSON.parse(model.json)
                    width: genreList.width
                    height: Math.max(48, rowContent.implicitHeight + 16)
                    radius: DesktopTheme.radius.md
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                RowLayout {
                    id: rowContent
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.leftMargin: 12 + (root.viewMode === "tree" ? entry.depth : 0) * 18
                    anchors.rightMargin: 12
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 10

                    Column {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        spacing: 2

                        DesktopText {
                            width: parent.width
                            text: String(entry.name || "")
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            width: parent.width
                            text: entry.detailText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    Row {
                        Layout.alignment: Qt.AlignVCenter
                        spacing: 6
                        DesktopButton {
                            text: "Members"
                            Accessible.name: text + ": " + String(entry.name || "")
                            size: "sm"
                            variant: "outline"
                            onClicked: root.openManage(entry)
                        }
                        DesktopButton {
                            text: "Edit"
                            Accessible.name: text + ": " + String(entry.name || "")
                            size: "sm"
                            variant: "outline"
                            onClicked: root.openEdit(entry)
                        }
                        DesktopButton {
                            text: "Delete"
                            Accessible.name: text + ": " + String(entry.name || "")
                            size: "sm"
                            variant: "destructive"
                            onClicked: root.openDelete(entry)
                        }
                    }
                }
                }
            }
        }
    }

    DesktopDialog {
        id: genreDialog
        objectName: "genreDialog"
        title: "Create Genre"
        confirmText: "Create"
        danger: false

        Binding {
            target: genreDialog.confirmButton
            property: "enabled"
            value: !root.dialogBusy && root.editName.trim().length > 0 && root.editSlug.trim().length > 0
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.dialogError.length > 0
                    text: root.dialogError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    objectName: "genreNameField"
                    width: parent.width
                    label: "Name"
                    placeholderText: "Rock"
                    text: root.editName
                    onTextChanged: {
                        if (text !== root.editName) {
                            root.editName = text;
                            if (!root.editing && !root.editSlugEdited) root.offerSlug(text);
                        }
                    }
                }

                DesktopTextField {
                    objectName: "genreSlugField"
                    width: parent.width
                    label: "Slug"
                    placeholderText: "rock"
                    text: root.editSlug
                    onTextChanged: {
                        if (text !== root.editSlug) {
                            root.editSlug = text;
                            root.editSlugEdited = true;
                        }
                    }
                }

                DesktopComboBox {
                    objectName: "genreParentField"
                    width: parent.width
                    label: "Parent Genre"
                    options: {
                        const items = [{ label: "None (root)", value: "" }];
                        for (let i = 0; i < root.genres.length; ++i) {
                            const g = root.genres[i];
                            if (root.editTarget && g.publicId === root.editTarget.publicId) continue;
                            items.push({ label: String(g.name || ""), value: String(g.publicId) });
                        }
                        return items;
                    }
                    value: root.editParentId
                    onOptionSelected: function(optionValue) { root.editParentId = optionValue }
                }

                DesktopTextField {
                    objectName: "genreMbidField"
                    width: parent.width
                    label: "MusicBrainz ID"
                    placeholderText: "optional"
                    text: root.editMbid
                    onTextChanged: if (text !== root.editMbid) root.editMbid = text
                }
            }
        }

        onAccepted: root.submitGenre()
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "deleteGenreDialog"
        title: "Delete Genre"
        message: ""
        confirmText: root.deleteBusy ? "Deleting..." : "Delete"
        danger: true

        Binding {
            target: deleteDialog.confirmButton
            property: "enabled"
            value: !root.deleteBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.deleteError.length > 0
                text: root.deleteError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitDelete()
    }

    DesktopDialog {
        id: manageDialog
        objectName: "genreMembersDialog"
        title: "Genre members"
        message: root.manageTarget ? "Add or remove songs and albums for " + String(root.manageTarget.name || "") + "." : ""
        confirmText: "Close"
        showCancel: false
        danger: false

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 10

                DesktopText {
                    width: parent.width
                    visible: root.manageError.length > 0
                    text: root.manageError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    objectName: "genreSongIdField"
                    width: parent.width
                    label: "Song public ID"
                    placeholderText: "song public ID"
                    text: root.manageSongId
                    onTextChanged: if (text !== root.manageSongId) root.manageSongId = text
                }

                Row {
                    spacing: 8
                    DesktopButton {
                        text: "Add song"
                        size: "sm"
                        variant: "primary"
                        onClicked: root.addSong()
                    }
                    DesktopButton {
                        text: "Remove song"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.removeSong()
                    }
                }

                DesktopTextField {
                    objectName: "genreAlbumIdField"
                    width: parent.width
                    label: "Album public ID"
                    placeholderText: "album public ID"
                    text: root.manageAlbumId
                    onTextChanged: if (text !== root.manageAlbumId) root.manageAlbumId = text
                }

                Row {
                    spacing: 8
                    DesktopButton {
                        text: "Add album"
                        size: "sm"
                        variant: "primary"
                        onClicked: root.addAlbum()
                    }
                    DesktopButton {
                        text: "Remove album"
                        size: "sm"
                        variant: "outline"
                        onClicked: root.removeAlbum()
                    }
                }
            }
        }
    }
}
