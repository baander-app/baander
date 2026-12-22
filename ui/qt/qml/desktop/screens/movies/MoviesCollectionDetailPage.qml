import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Personal movie collection detail: rename, delete, add/remove movies, and reorder with the
 * optimistic revision (`PUT /api/movies/collections/{publicId}/order`). A 409 conflict offers
 * a reload of the collection before ordering again.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "movies.collection"
    property bool selfNavigating: false
    property string title: "Collection"

    readonly property alias collection: collectionRead.value
    readonly property alias loading: collectionRead.loading
    readonly property alias notFound: collectionRead.notFound
    readonly property string errorMessage: root.notFound ? "" : collectionRead.errorMessage
    property bool saving: false
    property bool conflict: false
    property string saveError: ""
    property bool confirmDelete: false
    /** The saved name, which tells a name being typed from one that follows the collection. */
    property string savedName: ""

    readonly property string collectionId: root.param("publicId")
    readonly property var movies: root.collection && root.collection.movies ? root.collection.movies : []
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && root.collection !== null && root.movies.length === 0
    readonly property string displayTitle: root.collection && root.collection.name
        ? String(root.collection.name) : "Collection"
    readonly property string countText: {
        if (!root.collection) return "";
        const count = Number(root.collection.count) || root.movies.length;
        return count + (count === 1 ? " movie" : " movies");
    }

    readonly property alias stateView: stateViewItem
    readonly property alias nameField: nameFieldItem
    readonly property alias renameButton: renameButtonItem
    readonly property alias deleteButton: deleteButtonItem
    readonly property alias confirmDeleteButton: confirmDeleteButtonItem
    readonly property alias cancelDeleteButton: cancelDeleteButtonItem
    readonly property alias reloadButton: reloadButtonItem
    readonly property alias saveErrorText: saveErrorLabel
    readonly property alias confirmDeleteRow: confirmDeleteRowItem
    readonly property alias movieRepeater: movieRepeaterItem
    readonly property alias addDialog: addDialogItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path, replace) {
        if (!root.router) return;
        root.selfNavigating = true;
        try {
            if (replace === true && typeof root.router.replace === "function") root.router.replace(path);
            else if (typeof root.router.navigate === "function") root.router.navigate(path);
        } finally { root.selfNavigating = false; }
    }

    function load() {
        root.saveError = "";
        root.conflict = false;
        collectionRead.load();
    }

    /** Shows the collection a write answered with. */
    function applyCollection(data) {
        if (data) collectionRead.show(data, {});
        else collectionRead.refresh();
        root.saveError = "";
        root.conflict = false;
    }

    function rename() {
        if (root.saving || !root.collection) return;
        const name = root.nameField.text.trim();
        if (name.length === 0) return;
        if (!root.api || typeof root.api.patch !== "function") {
            root.saveError = "Could not save the collection. Try again.";
            return;
        }
        root.saving = true;
        root.saveError = "";
        root.conflict = false;
        const path = "/api/movies/collections/" + root.encode(root.collectionId);
        root.api.patch(path, { name: name }, function(response) {
            root.saving = false;
            if (!response || response.ok !== true) {
                root.saveError = response && response.error ? String(response.error)
                    : "Could not save the collection. Try again.";
                return;
            }
            root.savedName = name;
            root.applyCollection(response.data && response.data.data);
        });
    }

    function requestDelete() {
        root.confirmDelete = true;
    }

    function cancelDelete() {
        root.confirmDelete = false;
    }

    function confirmDeleteCollection() {
        if (root.saving) return;
        if (!root.api || typeof root.api.remove !== "function") {
            root.saveError = "Could not save the collection. Try again.";
            return;
        }
        root.saving = true;
        root.saveError = "";
        const path = "/api/movies/collections/" + root.encode(root.collectionId);
        root.api.remove(path, {}, function(response) {
            root.saving = false;
            if (!response || response.ok !== true) {
                root.saveError = response && response.error ? String(response.error)
                    : "Could not save the collection. Try again.";
                return;
            }
            root.confirmDelete = false;
            root.navigate("/movies/collections");
        });
    }

    function moveMovie(index, delta) {
        if (root.saving || root.conflict || !root.collection) return;
        const target = index + delta;
        if (index < 0 || index >= root.movies.length || target < 0 || target >= root.movies.length) return;
        const ids = [];
        for (let i = 0; i < root.movies.length; ++i) ids.push(String(root.movies[i].publicId));
        const current = ids[index];
        ids[index] = ids[target];
        ids[target] = current;
        root.saveOrder(ids);
    }

    function saveOrder(movieIds) {
        if (!root.api || typeof root.api.put !== "function" || !root.collection) return;
        root.saving = true;
        root.saveError = "";
        root.conflict = false;
        const path = "/api/movies/collections/" + root.encode(root.collectionId) + "/order";
        const revision = Number(root.collection.revision) || 0;
        root.api.put(path, { revision: revision, movieIds: movieIds }, function(response) {
            root.saving = false;
            if (!response || response.ok !== true) {
                if (response && response.status === 409) {
                    root.conflict = true;
                    root.saveError = "This collection changed. Reload it before changing its order.";
                    return;
                }
                root.saveError = response && response.error ? String(response.error)
                    : "Could not save the collection. Try again.";
                return;
            }
            root.applyCollection(response.data && response.data.data);
        });
    }

    function reloadOrder() {
        root.load();
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: collectionRead
        api: root.api
        path: root.collectionId.length > 0 ? "/api/movies/collections/" + root.encode(root.collectionId) : ""
        failure: "Could not load this collection. Try again."
        families: ["catalog"]
        // After a conflict the member asks for the new order with Reload.
        held: root.saving || root.conflict
        onChanged: {
            const name = root.collection ? String(root.collection.name) : "";
            if (nameFieldItem.text.trim() === root.savedName) nameFieldItem.text = name;
            root.savedName = name;
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.loading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            RowLayout {
                width: parent.width
                spacing: 10

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    Layout.alignment: Qt.AlignVCenter
                    text: root.displayTitle
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    Layout.alignment: Qt.AlignVCenter
                    visible: text.length > 0
                    text: root.countText
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }

                DesktopButton {
                    objectName: "collectionAllLink"
                    Layout.alignment: Qt.AlignVCenter
                    text: "All collections"
                    variant: "link"
                    size: "sm"
                    onClicked: root.navigate("/movies/collections")
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.notFound
                emptyTitle: "Collection not found"
                emptyDescription: "This collection is unavailable."
                loadingText: "Loading collection…"
                onRetryRequested: root.load()
            }

            Column {
                width: parent.width
                spacing: 12
                visible: root.collection !== null && !root.loading && root.errorMessage.length === 0

                Flow {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: nameFieldItem
                        objectName: "collectionRenameField"
                        width: Math.min(320, parent.width)
                        placeholderText: "Collection name"
                        maximumLength: 255
                        onAccepted: root.rename()
                    }

                    DesktopButton {
                        id: renameButtonItem
                        objectName: "collectionRenameButton"
                        text: "Rename"
                        variant: "outline"
                        size: "sm"
                        enabled: !root.saving && nameFieldItem.text.trim().length > 0
                            && nameFieldItem.text.trim() !== root.displayTitle
                        onClicked: root.rename()
                    }

                    DesktopButton {
                        id: deleteButtonItem
                        objectName: "collectionDeleteButton"
                        text: "Delete collection"
                        variant: "ghost"
                        size: "sm"
                        enabled: !root.saving && !root.confirmDelete
                        onClicked: root.requestDelete()
                    }
                }

                Column {
                    id: confirmDeleteRowItem
                    width: parent.width
                    spacing: 8
                    visible: root.confirmDelete

                    DesktopText {
                        width: parent.width
                        text: "Delete this collection? Its movies stay in your library."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Row {
                        spacing: 8

                        DesktopButton {
                            id: confirmDeleteButtonItem
                            objectName: "collectionConfirmDeleteButton"
                            text: "Confirm delete"
                            variant: "destructive"
                            size: "sm"
                            enabled: !root.saving
                            onClicked: root.confirmDeleteCollection()
                        }

                        DesktopButton {
                            id: cancelDeleteButtonItem
                            objectName: "collectionCancelDeleteButton"
                            text: "Cancel"
                            variant: "ghost"
                            size: "sm"
                            onClicked: root.cancelDelete()
                        }
                    }
                }

                Rectangle {
                    width: parent.width
                    height: saveColumn.implicitHeight + 24
                    radius: DesktopTheme.radius.md
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1
                    visible: root.saveError.length > 0

                    Column {
                        id: saveColumn
                        x: 12
                        y: 12
                        width: parent.width - 24
                        spacing: 8

                        DesktopText {
                            id: saveErrorLabel
                            objectName: "collectionSaveError"
                            width: parent.width
                            text: root.saveError
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopButton {
                            id: reloadButtonItem
                            objectName: "collectionReloadButton"
                            visible: root.conflict
                            text: root.saving ? "Reloading collection" : "Reload collection"
                            variant: "secondary"
                            size: "sm"
                            enabled: !root.saving
                            onClicked: root.reloadOrder()
                        }
                    }
                }

                DesktopText {
                    width: parent.width
                    visible: root.empty
                    text: "Add movies from their menus to start this collection."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Flow {
                    width: parent.width
                    spacing: 20

                    Repeater {
                        id: movieRepeaterItem
                        model: DesktopRowModel { items: root.movies }
                        delegate: Column {
                            id: movieItem
                            spacing: 6
                            width: 168

                            readonly property var movieData: JSON.parse(model.json)

                            DesktopMovieCard {
                                movie: movieItem.movieData
                                api: root.api
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                collectionId: root.collectionId
                                onChanged: collectionRead.refresh()
                                onAddToCollectionRequested: function(movie) {
                                    addDialogItem.openFor(movie.publicId, movie.title);
                                }
                            }

                            Row {
                                width: parent.width
                                spacing: 6

                                DesktopButton {
                                    objectName: "collectionMoveUp-" + index
                                    width: Math.round((parent.width - 6) / 2)
                                    height: 28
                                    text: "Up"
                                    iconName: "chevron-up"
                                    variant: "ghost"
                                    size: "sm"
                                    enabled: index > 0 && !root.saving && !root.conflict
                                    onClicked: root.moveMovie(index, -1)
                                }

                                DesktopButton {
                                    objectName: "collectionMoveDown-" + index
                                    width: Math.round((parent.width - 6) / 2)
                                    height: 28
                                    text: "Down"
                                    iconName: "chevron-down"
                                    variant: "ghost"
                                    size: "sm"
                                    enabled: index < root.movies.length - 1 && !root.saving && !root.conflict
                                    onClicked: root.moveMovie(index, 1)
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
