import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The member's playlists and those shared with them, with a form for a new one. */
FocusScope {
    id: page
    objectName: "musicPlaylistsPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.playlists"
    property string title: "Playlists"
    property string subtitle: "Your playlists and playlists shared with you."

    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property string statusMessage: ""
    property var playlists: []
    property int generation: 0
    property bool showCreate: false
    property string newName: ""
    property string newDescription: ""
    property bool isSmart: false
    property var smartRules: []
    property string createError: ""
    property bool createBusy: false
    property string deleteTargetId: ""
    property string deleteTargetName: ""
    property bool deleteBusy: false

    readonly property string viewerPublicId: {
        const value = page.auth;
        if (!value) return "";
        if (value.publicId) return String(value.publicId);
        if (value.profile && value.profile.publicId) return String(value.profile.publicId);
        if (value.user && value.user.publicId) return String(value.user.publicId);
        return "";
    }

    readonly property alias apiHelper: helper
    readonly property alias liveReload: liveReload
    readonly property alias createButton: createButton
    readonly property alias createPanel: createPanel
    readonly property alias nameField: nameField
    readonly property alias descriptionField: descriptionField
    readonly property alias smartCheck: smartCheck
    readonly property alias smartEditor: smartEditor
    readonly property alias createSubmitButton: createSubmitButton
    readonly property alias cancelCreateButton: cancelCreateButton
    readonly property alias stateView: stateView
    readonly property alias playlistsColumn: playlistsColumn
    readonly property alias actionErrorText: actionErrorText
    readonly property alias statusText: statusText
    readonly property alias deleteDialog: deleteDialog
    readonly property alias editDialog: editDialog

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        if (page.state === "ready") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    function isOwner(playlist) {
        return page.viewerPublicId.length > 0 && playlist &&
            String(playlist.ownerPublicId || "") === page.viewerPublicId;
    }

    function isShared(playlist) {
        return page.viewerPublicId.length > 0 && playlist &&
            String(playlist.ownerPublicId || "") !== page.viewerPublicId;
    }

    function playlistMeta(playlist) {
        const description = playlist && playlist.description ? String(playlist.description) : "";
        const count = playlist && playlist.songCount !== undefined ? Number(playlist.songCount) : 0;
        const parts = [];
        if (description.length > 0) parts.push(description);
        parts.push(count === 1 ? "1 song" : count + " songs");
        return parts.join(" · ");
    }

    function load() {
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.playlists = [];
        page.fetchPage(++page.generation, 0, [], null);
    }

    /** With `done`, the read replaces what is shown only once it answers and keeps it when it fails. */
    function fetchPage(generation, offset, rows, done) {
        helper.get("/api/playlists/", { limit: 100, offset: offset }, function(response) {
            if (generation !== page.generation) {
                if (done) done(false);
                return;
            }
            if (!helper.ok(response)) {
                const refused = liveReload.refused(response);
                if (!done || refused || page.state === "loading") {
                    page.playlists = [];
                    page.state = "error";
                    page.errorMessage = helper.errorMessage(response, "Could not load playlists.");
                }
                if (done) done(refused);
                return;
            }
            const raw = helper.arrayOf(helper.payload(response));
            const merged = rows.concat(raw);
            const meta = helper.meta(response);
            const total = meta.total !== undefined ? Number(meta.total) : merged.length;
            if (raw.length >= 100 && merged.length < total) {
                page.fetchPage(generation, merged.length, merged, done);
                return;
            }
            if (liveReload.differs(page.playlists, merged)) page.playlists = merged;
            page.state = merged.length === 0 ? "empty" : "ready";
            if (done) done(true);
        });
    }

    function openCreateForm() {
        page.showCreate = true;
        page.createError = "";
        page.newName = "";
        page.newDescription = "";
        page.isSmart = false;
        page.smartRules = [];
        if (smartCheck) smartCheck.checked = false;
        Qt.callLater(function() { if (nameField) nameField.focusInput(); });
    }

    function closeCreateForm() {
        page.showCreate = false;
        page.createError = "";
        page.newName = "";
        page.newDescription = "";
        page.isSmart = false;
        page.smartRules = [];
        if (smartCheck) smartCheck.checked = false;
    }

    function createPlaylist() {
        const name = page.newName.trim();
        const description = page.newDescription.trim();
        if (name.length === 0) {
            page.createError = "Playlist name is required.";
            return;
        }
        if (name.length > 255) {
            page.createError = "Playlist name must be 255 characters or fewer.";
            return;
        }
        if (description.length > 2000) {
            page.createError = "Description must be 2000 characters or fewer.";
            return;
        }
        if (page.createBusy) return;
        const rules = [];
        if (page.isSmart) {
            const source = Array.isArray(page.smartRules) ? page.smartRules : [];
            if (source.length > 50) {
                page.createError = "A smart playlist holds at most 50 rules.";
                return;
            }
            for (let i = 0; i < source.length; ++i) {
                const rule = source[i] || {};
                const value = String(rule.value || "");
                if (value.length > 255) {
                    page.createError = "A smart rule value must be 255 characters or fewer.";
                    return;
                }
                rules.push({
                    field: String(rule.field || "genre"),
                    operator: String(rule.operator || "equals"),
                    value: value
                });
            }
        }
        page.createBusy = true;
        page.createError = "";
        page.actionError = "";
        page.statusMessage = "";
        helper.post("/api/playlists/", {
            name: name,
            description: description.length > 0 ? description : null,
            isPublic: false,
            isCollaborative: false,
            isSmart: page.isSmart,
            smartRules: page.isSmart ? rules : []
        }, function(response) {
            page.createBusy = false;
            if (!helper.ok(response)) {
                page.createError = helper.errorMessage(response, "Failed to create playlist.");
                return;
            }
            page.statusMessage = page.isSmart ? "Smart playlist created." : "Playlist created.";
            page.closeCreateForm();
            page.load();
        });
    }

    function requestDelete(playlist) {
        if (!playlist) return;
        page.deleteTargetId = String(playlist.publicId || "");
        page.deleteTargetName = String(playlist.name || "");
        page.deleteBusy = false;
        deleteDialog.open();
    }

    function confirmDelete() {
        if (page.deleteBusy || page.deleteTargetId.length === 0) return;
        page.deleteBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        const generation = ++page.generation;
        const targetId = page.deleteTargetId;
        helper.remove("/api/playlists/" + encodeURIComponent(targetId), function(response) {
            page.deleteBusy = false;
            deleteDialog.reject();
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Failed to delete playlist.");
                return;
            }
            page.statusMessage = "Playlist deleted.";
            page.deleteTargetId = "";
            page.load();
        });
    }

    function openPlaylist(playlist) {
        if (!playlist || !playlist.publicId) return;
        page.navigate("/music/playlists/" + encodeURIComponent(String(playlist.publicId)));
    }

    function openEdit(playlist) {
        if (!playlist) return;
        editDialog.openFor(playlist);
    }

    function reloadAfterEdit() {
        page.statusMessage = "Playlist updated.";
        page.load();
    }

    Component.onCompleted: page.load()

    MusicApi { id: helper; api: page.api }

    DesktopLiveReload {
        id: liveReload
        families: ["playlists"]
        reload: done => page.fetchPage(++page.generation, 0, [], done)
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopButton {
                id: createButton
                objectName: "musicPlaylistsCreate"
                text: page.showCreate ? "Cancel" : "New playlist"
                iconName: page.showCreate ? "close" : "plus"
                size: "sm"
                variant: "primary"
                onClicked: {
                    if (page.showCreate) page.closeCreateForm();
                    else page.openCreateForm();
                }
            }
        }

        DesktopText {
            id: actionErrorText
            objectName: "musicPlaylistsError"
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            id: statusText
            objectName: "musicPlaylistsStatus"
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        Rectangle {
            id: createPanel
            objectName: "musicPlaylistsCreatePanel"
            visible: page.showCreate
            width: parent.width
            height: visible ? createColumn.implicitHeight + 28 : 0
            color: DesktopTheme.color.card
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.lg

            Column {
                id: createColumn
                x: 14
                y: 14
                width: Math.max(0, parent.width - 28)
                spacing: 10

                DesktopText {
                    text: "New playlist"
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.cardForeground
                }

                DesktopTextField {
                    id: nameField
                    objectName: "musicPlaylistNameField"
                    width: parent.width
                    label: "Name"
                    maximumLength: 255
                    placeholderText: "Playlist name"
                    text: page.newName
                    readOnly: page.createBusy
                    onTextChanged: page.newName = text
                }

                DesktopTextField {
                    id: descriptionField
                    objectName: "musicPlaylistDescriptionField"
                    width: parent.width
                    label: "Description"
                    placeholderText: "Description (optional)"
                    text: page.newDescription
                    readOnly: page.createBusy
                    onTextChanged: page.newDescription = text
                }

                DesktopCheckBox {
                    id: smartCheck
                    objectName: "musicPlaylistSmartCheck"
                    text: "Smart playlist"
                    checked: page.isSmart
                    enabled: !page.createBusy
                    onToggled: function(checked) { page.isSmart = checked; }
                }

                MusicSmartRuleEditor {
                    id: smartEditor
                    objectName: "musicPlaylistSmartEditor"
                    visible: page.isSmart
                    width: parent.width
                    height: visible ? implicitHeight : 0
                    rules: page.smartRules
                    disabled: page.createBusy
                    onRulesEdited: function(rules) { page.smartRules = rules; }
                }

                DesktopText {
                    visible: page.createError.length > 0
                    width: parent.width
                    text: page.createError
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Row {
                    spacing: 8

                    DesktopButton {
                        id: createSubmitButton
                        objectName: "musicPlaylistCreateSubmit"
                        text: page.createBusy ? "Creating..." : "Create"
                        variant: "primary"
                        size: "sm"
                        enabled: !page.createBusy
                        onClicked: page.createPlaylist()
                    }

                    DesktopButton {
                        id: cancelCreateButton
                        objectName: "musicPlaylistCreateCancel"
                        text: "Cancel"
                        variant: "ghost"
                        size: "sm"
                        enabled: !page.createBusy
                        onClicked: page.closeCreateForm()
                    }
                }
            }
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - 120)

            MusicStatePanel {
                id: stateView
                anchors.fill: parent
                visible: page.state !== "ready"
                state: page.state === "empty" ? "empty" : (page.state === "error" ? "error" : "loading")
                errorMessage: page.errorMessage
                loadingText: "Loading playlists..."
                emptyTitle: "No playlists yet"
                emptyDescription: "Create a playlist to collect songs."
                onRetryRequested: page.load()
            }

            DesktopPageScrollArea {
                anchors.fill: parent
                router: page.router
                ready: page.state === "ready"
                visible: page.state === "ready"

                Column {
                    id: playlistsColumn
                    objectName: "musicPlaylistsList"
                    width: Math.max(0, parent.width)
                    spacing: 4

                    Repeater {
                        model: DesktopRowModel { items: page.playlists }

                        delegate: FocusScope {
                            id: playlistRow
                            readonly property var playlist: JSON.parse(model.json)
                            readonly property string positionKey: String(playlist.publicId || "")
                            readonly property bool owner: page.isOwner(playlist)
                            readonly property bool shared: page.isShared(playlist)
                            objectName: "musicPlaylistRow-" + index
                            width: playlistsColumn.width
                            height: 56
                            activeFocusOnTab: true

                            Rectangle {
                                anchors.fill: parent
                                radius: DesktopTheme.radius.md
                                color: rowMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"
                                border.width: parent.activeFocus ? DesktopTheme.focus.ringWidth : 0
                                border.color: DesktopTheme.focus.ringColor
                            }

                            Item {
                                anchors.left: parent.left
                                anchors.right: rowActions.left
                                anchors.top: parent.top
                                anchors.bottom: parent.bottom
                                anchors.leftMargin: 10
                                anchors.rightMargin: 8

                                MouseArea {
                                    id: rowMouse
                                    anchors.fill: parent
                                    hoverEnabled: true
                                    cursorShape: Qt.PointingHandCursor
                                    onClicked: {
                                        parent.forceActiveFocus();
                                        page.openPlaylist(playlist);
                                    }
                                }

                                Column {
                                    anchors.verticalCenter: parent.verticalCenter
                                    width: parent.width
                                    spacing: 2

                                    Row {
                                        width: parent.width
                                        spacing: 8

                                        DesktopText {
                                            width: Math.min(implicitWidth, parent.width - badges.width - 8)
                                            text: String(playlist.name || "Playlist")
                                            typeRole: DesktopTheme.text.bodySm
                                            fontWeight: 500
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        Row {
                                            id: badges
                                            spacing: 6

                                            DesktopBadge {
                                                visible: playlistRow.shared
                                                text: "Shared with you"
                                                variant: "info"
                                            }

                                            DesktopBadge {
                                                visible: playlist.isSmart === true
                                                text: "Smart"
                                                variant: "outline"
                                            }
                                        }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: page.playlistMeta(playlist)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }
                            }

                            Keys.onPressed: event => {
                                if (event.key !== Qt.Key_Return && event.key !== Qt.Key_Enter && event.key !== Qt.Key_Space) return;
                                page.openPlaylist(playlist);
                                event.accepted = true;
                            }

                            Row {
                                id: rowActions
                                anchors.right: parent.right
                                anchors.rightMargin: 6
                                anchors.verticalCenter: parent.verticalCenter
                                spacing: 2

                                DesktopIconButton {
                                    objectName: "musicPlaylistEdit-" + index
                                    visible: parent.parent.owner
                                    iconName: "edit"
                                    tooltip: "Edit playlist"
                                    size: "iconXs"
                                    variant: "ghost"
                                    onClicked: page.openEdit(playlist)
                                }

                                DesktopIconButton {
                                    objectName: "musicPlaylistDelete-" + index
                                    visible: parent.parent.owner
                                    iconName: "trash"
                                    tooltip: "Delete playlist"
                                    size: "iconXs"
                                    variant: "ghost"
                                    onClicked: page.requestDelete(playlist)
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "musicPlaylistDeleteDialog"
        title: "Delete playlist"
        message: "Delete \"" + page.deleteTargetName + "\"? This cannot be undone."
        confirmText: page.deleteBusy ? "Deleting..." : "Delete"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: page.confirmDelete()
    }

    MusicEditPlaylistDialog {
        id: editDialog
        api: page.api
        current: page.playlists.find(playlist => String(playlist.publicId || "") === editDialog.playlistPublicId) || ({})
        onUpdated: page.reloadAfterEdit()
    }
}
