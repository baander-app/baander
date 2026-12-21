import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Genres tab: list/tree view, create/edit/delete genres and attach or remove songs and albums. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var genres: []
    property bool loading: false
    property string errorText: ""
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

    property alias genreRepeater: genreRepeater
    property alias createButton: createButton
    property alias genreDialog: genreDialog
    property alias deleteDialog: deleteDialog
    property alias manageDialog: manageDialog
    property alias listToggle: listToggle
    property alias treeToggle: treeToggle

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function slugify(text) {
        return String(text || "").toLowerCase().trim()
            .replace(/[^a-z0-9]+/g, "-")
            .replace(/^-+|-+$/g, "");
    }

    function parentName(parentId) {
        if (!parentId) return "-";
        for (let i = 0; i < root.genres.length; ++i) {
            if (root.genres[i].publicId === parentId) return String(root.genres[i].name || "");
        }
        return "-";
    }

    function depthOf(genre, guard) {
        let depth = 0;
        let current = genre;
        const seen = {};
        while (current && current.parentId && !seen[current.publicId] && depth < 16) {
            seen[current.publicId] = true;
            let parent = null;
            for (let i = 0; i < root.genres.length; ++i) {
                if (root.genres[i].publicId === current.parentId) { parent = root.genres[i]; break; }
            }
            if (!parent) break;
            depth += 1;
            current = parent;
        }
        return depth;
    }

    function sortedTreeGenres() {
        const out = [];
        const children = {};
        const roots = [];
        for (let i = 0; i < root.genres.length; ++i) {
            const genre = root.genres[i];
            const parent = genre.parentId || "";
            if (parent.length === 0) roots.push(genre);
            else {
                if (!children[parent]) children[parent] = [];
                children[parent].push(genre);
            }
        }
        function visit(list, depth) {
            for (let i = 0; i < list.length; ++i) {
                out.push({ genre: list[i], depth: depth });
                const next = children[list[i].publicId];
                if (next) visit(next, depth + 1);
            }
        }
        visit(roots, 0);
        if (out.length < root.genres.length) {
            for (let i = 0; i < root.genres.length; ++i) out.push({ genre: root.genres[i], depth: root.depthOf(root.genres[i]) });
        }
        return out;
    }

    function reload() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.getWithQuery("/api/genres/", { flat: true }, function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.errorText = root.apiError(response, "Failed to load genres.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.genres = Array.isArray(data) ? data : [];
            root.genreRepeater.model = root.viewMode === "tree" ? root.sortedTreeGenres() : root.genres;
        });
    }

    function refreshModel() {
        root.genreRepeater.model = root.viewMode === "tree" ? root.sortedTreeGenres() : root.genres;
    }

    function setView(mode) {
        root.viewMode = mode;
        root.refreshModel();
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

    function reopenGenreDialog() {
        Qt.callLater(function() { if (!root.genreDialog.opened) root.genreDialog.open(); });
    }

    function submissionPayload() {
        return {
            name: root.editName.trim(),
            slug: root.editSlug.trim(),
            parentId: root.editParentId.length > 0 ? root.editParentId : null,
            mbid: root.editMbid.trim().length > 0 ? root.editMbid.trim() : null
        };
    }

    function submitGenre() {
        if (root.dialogBusy) return;
        const payload = root.submissionPayload();
        if (payload.name.length === 0 || payload.slug.length === 0) {
            root.dialogError = "Name and slug are required.";
            root.reopenGenreDialog();
            return;
        }
        if (!root.api) {
            root.dialogError = "Administrator API is not available.";
            root.reopenGenreDialog();
            return;
        }
        root.dialogBusy = true;
        root.dialogError = "";
        if (root.editing && root.editTarget) {
            const originalSlug = String(root.editTarget.slug || "");
            root.api.patch("/api/genres/" + encodeURIComponent(originalSlug), {
                name: payload.name,
                slug: payload.slug,
                parentId: payload.parentId,
                mbid: payload.mbid
            }, function(response) {
                root.dialogBusy = false;
                if (!response || !response.ok) {
                    root.dialogError = root.apiError(response, "Failed to update genre.");
                    root.reopenGenreDialog();
                    return;
                }
                root.genreDialog.close();
                root.noticeText = "Genre updated.";
                root.actionError = "";
                root.reload();
            });
        } else {
            root.api.post("/api/genres/", payload, function(response) {
                root.dialogBusy = false;
                if (!response || !response.ok) {
                    root.dialogError = root.apiError(response, "Failed to create genre.");
                    root.reopenGenreDialog();
                    return;
                }
                root.genreDialog.close();
                root.noticeText = "Genre created.";
                root.actionError = "";
                root.reload();
            });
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

    function reopenDeleteDialog() {
        Qt.callLater(function() { if (!root.deleteDialog.opened) root.deleteDialog.open(); });
    }

    function submitDelete() {
        if (root.deleteBusy || !root.deleteTarget) return;
        if (!root.api) {
            root.deleteError = "Administrator API is not available.";
            root.reopenDeleteDialog();
            return;
        }
        root.deleteBusy = true;
        root.deleteError = "";
        root.api.remove("/api/genres/" + encodeURIComponent(String(root.deleteTarget.slug)), {}, function(response) {
            root.deleteBusy = false;
            if (!response || !response.ok) {
                root.deleteError = root.apiError(response, "Failed to delete genre.");
                root.reopenDeleteDialog();
                return;
            }
            root.deleteDialog.close();
            root.noticeText = "Genre deleted.";
            root.actionError = "";
            root.reload();
        });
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

    function manageRequest(method, suffix, body, failure) {
        if (!root.api || !root.manageTarget) return;
        root.manageError = "";
        const path = "/api/genres/" + encodeURIComponent(String(root.manageTarget.slug)) + suffix;
        if (method === "post") {
            root.api.post(path, body, function(response) {
                if (!response || !response.ok) {
                    root.manageError = root.apiError(response, failure);
                    return;
                }
                root.noticeText = "Genre membership updated.";
            });
        } else {
            root.api.remove(path, {}, function(response) {
                if (!response || !response.ok) {
                    root.manageError = root.apiError(response, failure);
                    return;
                }
                root.noticeText = "Genre membership removed.";
            });
        }
    }

    function addSong() {
        const id = root.manageSongId.trim();
        if (id.length === 0) { root.manageError = "Enter a song public ID."; return; }
        root.manageRequest("post", "/songs", { songId: id }, "Failed to add song to genre.");
    }

    function removeSong() {
        const id = root.manageSongId.trim();
        if (id.length === 0) { root.manageError = "Enter a song public ID."; return; }
        root.manageRequest("remove", "/songs/" + encodeURIComponent(id), {}, "Failed to remove song from genre.");
    }

    function addAlbum() {
        const id = root.manageAlbumId.trim();
        if (id.length === 0) { root.manageError = "Enter an album public ID."; return; }
        root.manageRequest("post", "/albums", { albumId: id }, "Failed to add album to genre.");
    }

    function removeAlbum() {
        const id = root.manageAlbumId.trim();
        if (id.length === 0) { root.manageError = "Enter an album public ID."; return; }
        root.manageRequest("remove", "/albums/" + encodeURIComponent(id), {}, "Failed to remove album from genre.");
    }

    Component.onCompleted: reload()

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
                            variant: root.viewMode === "list" ? "secondary" : "ghost"
                            onClicked: root.setView("list")
                        }
                        DesktopButton {
                            id: treeToggle
                            objectName: "genresTreeViewButton"
                            text: "Tree"
                            size: "sm"
                            variant: root.viewMode === "tree" ? "secondary" : "ghost"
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

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.genres.length > 0

                Column {
                    width: parent.width
                    spacing: 4
                    topPadding: 4
                    bottomPadding: 24

                    Repeater {
                        id: genreRepeater
                        model: root.genres
                        delegate: Rectangle {
                            readonly property var entry: root.viewMode === "tree" ? modelData.genre : modelData
                            readonly property int entryDepth: root.viewMode === "tree" ? modelData.depth : 0
                            width: parent.width
                            height: Math.max(48, rowContent.implicitHeight + 16)
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            RowLayout {
                                id: rowContent
                                anchors.left: parent.left
                                anchors.right: parent.right
                                anchors.leftMargin: 12 + entryDepth * 18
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
                                        text: {
                                            const parts = [];
                                            if (String(entry.slug || "").length > 0) parts.push(String(entry.slug));
                                            parts.push(entry.mbid ? String(entry.mbid).slice(0, 8) + "..." : "-");
                                            parts.push(root.parentName(entry.parentId));
                                            return parts.join(" · ");
                                        }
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
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openManage(entry)
                                    }
                                    DesktopButton {
                                        text: "Edit"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openEdit(entry)
                                    }
                                    DesktopButton {
                                        text: "Delete"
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
                            if (!root.editing && !root.editSlugEdited) root.editSlug = root.slugify(text);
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
