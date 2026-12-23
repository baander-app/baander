import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Personal movie collection detail: rename, delete, add/remove movies, and reorder with the
 * revision that is shown. When somebody else has changed the collection, a reload comes before
 * ordering again.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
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
    readonly property alias saving: actions.busy
    property bool conflict: false
    property string saveError: ""
    property bool confirmDelete: false
    /** The saved name, which tells a name being typed from one that follows the collection. */
    property string savedName: ""

    readonly property string collectionId: root.param("publicId")
    readonly property alias movies: collectionRead.rows
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && root.collection !== null && root.movies.length === 0
    readonly property string displayTitle: root.collection && root.collection.name
        ? String(root.collection.name) : "Collection"
    readonly property string countText: root.collection ? String(root.collection.countText) : ""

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

    /** Shows what a write of the page answered. The core has put the new collection into the read by then. */
    function save(name, parameters, saved) {
        if (root.saving) return;
        root.saveError = "";
        root.conflict = false;
        actions.call(name, Object.assign({ collectionId: root.collectionId }, parameters), answer => {
            if (answer.ok) saved();
            else root.saveError = answer.error;
            root.conflict = answer.status === 409;
        });
    }

    function rename() {
        const name = root.nameField.text.trim();
        if (!root.collection || name.length === 0) return;
        root.save("movies.renameCollection", { name: name }, () => root.savedName = name);
    }

    function requestDelete() {
        root.confirmDelete = true;
    }

    function cancelDelete() {
        root.confirmDelete = false;
    }

    function confirmDeleteCollection() {
        root.save("movies.deleteCollection", {}, () => {
            root.confirmDelete = false;
            root.navigate("/movies/collections");
        });
    }

    function moveMovie(index, delta) {
        if (root.saving || root.conflict || !root.collection) return;
        const target = index + delta;
        if (index < 0 || index >= root.movies.length || target < 0 || target >= root.movies.length) return;
        const ids = root.movies.map(movie => movie.publicId);
        [ids[index], ids[target]] = [ids[target], ids[index]];
        root.save("movies.orderCollection", { revision: root.collection.revision, movieIds: ids }, () => {});
    }

    function reloadOrder() {
        root.saveError = "";
        root.conflict = false;
        collectionRead.retry();
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: collectionRead
        client: root.client
        name: "movies.collection"
        parameters: ({ collectionId: root.collectionId })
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
                onRetryRequested: collectionRead.retry()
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
                                client: root.client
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
        client: root.client
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
