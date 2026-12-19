import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Chooses one of the member's personal movie collections and adds the movie to it.
 * Loads `GET /api/movies/collections` with paging and saves with
 * `PUT /api/movies/collections/{publicId}/movies/{moviePublicId}`.
 */
Popup {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string movieId: ""
    property string movieTitle: ""
    property var collections: []
    property var meta: ({})
    property int page: 1
    property bool loading: false
    property bool saving: false
    property string errorMessage: ""
    property string saveError: ""

    readonly property alias collectionRepeater: collectionRepeaterItem
    readonly property alias retryButton: retryButtonItem
    readonly property alias closeButton: closeButtonItem
    readonly property alias createCollectionButton: createCollectionButtonItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem

    signal added(string collectionId)
    signal createCollectionRequested()

    modal: true
    focus: true
    padding: 20
    width: parent && parent.width > 0 ? Math.min(480, parent.width - 48) : 480
    x: parent ? Math.round((parent.width - width) / 2) : 0
    y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
    closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
    background: Rectangle {
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        radius: DesktopTheme.radius.xl
    }

    onClosed: {
        root.loading = false;
        root.saving = false;
    }

    function openFor(id, title) {
        root.movieId = String(id || "");
        root.movieTitle = String(title || "");
        root.collections = [];
        root.meta = {};
        root.page = 1;
        root.errorMessage = "";
        root.saveError = "";
        root.open();
        root.loadPage(1);
    }

    function loadPage(page) {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.loading = false;
            root.errorMessage = "The collection list is unavailable.";
            return;
        }
        root.loading = true;
        root.errorMessage = "";
        const requested = Math.max(1, Number(page) || 1);
        root.api.getWithQuery("/api/movies/collections", { page: requested, limit: 20 }, function(response) {
            root.loading = false;
            if (!response || response.ok !== true) {
                root.errorMessage = response && response.error ? String(response.error)
                    : "Could not load your collections. Try again.";
                return;
            }
            const body = response.data || {};
            root.collections = Array.isArray(body.data) ? body.data : [];
            root.meta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.page = Number(root.meta.current_page) || requested;
        });
    }

    function chooseCollection(collectionId) {
        if (root.saving) return;
        if (!root.api || typeof root.api.put !== "function") {
            root.saveError = "Could not add the movie. Try again.";
            return;
        }
        root.saving = true;
        root.saveError = "";
        const id = String(collectionId || "");
        root.api.put("/api/movies/collections/" + encodeURIComponent(id) + "/movies/" + encodeURIComponent(root.movieId),
                     {}, function(response) {
            root.saving = false;
            if (!response || response.ok !== true) {
                root.saveError = response && response.error ? String(response.error)
                    : "Could not add the movie. Try again.";
                return;
            }
            root.added(id);
            root.close();
        });
    }

    function previousPage() {
        if (root.page > 1) root.loadPage(root.page - 1);
    }

    function nextPage() {
        const last = Number(root.meta.last_page) || 1;
        if (root.page < last) root.loadPage(root.page + 1);
    }

    contentItem: FocusScope {
        id: content
        focus: true
        implicitHeight: contentColumn.implicitHeight
        width: root.availableWidth

        Column {
            id: contentColumn
            width: parent.width
            spacing: 12

            DesktopText {
                width: parent.width
                text: "Add to collection"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.popoverForeground
                elide: Text.ElideRight
            }

            DesktopText {
                width: parent.width
                visible: root.movieTitle.length > 0
                text: root.movieTitle
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Item {
                width: parent.width
                height: root.loading || root.errorMessage.length > 0
                    ? 96 : Math.min(280, Math.max(40, listColumn.implicitHeight))
                visible: root.loading || root.errorMessage.length > 0 || root.collections.length === 0
                    || root.collections.length > 0

                Column {
                    id: loadingColumn
                    anchors.centerIn: parent
                    spacing: 8
                    visible: root.loading

                    DesktopSpinner {
                        anchors.horizontalCenter: parent.horizontalCenter
                        width: 22
                        height: 22
                        running: root.loading
                    }

                    DesktopText {
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "Loading collections…"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                Column {
                    anchors.centerIn: parent
                    spacing: 8
                    visible: !root.loading && root.errorMessage.length > 0

                    DesktopText {
                        text: root.errorMessage
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        width: Math.min(parent.width, 360)
                        horizontalAlignment: Text.AlignHCenter
                    }

                    DesktopButton {
                        id: retryButtonItem
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "Retry"
                        size: "sm"
                        onClicked: root.loadPage(root.page)
                    }
                }

                Column {
                    anchors.centerIn: parent
                    spacing: 8
                    visible: !root.loading && root.errorMessage.length === 0 && root.collections.length === 0

                    DesktopText {
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "No collections yet."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopButton {
                        id: createCollectionButtonItem
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "Create a collection"
                        size: "sm"
                        visible: true
                        onClicked: {
                            root.close();
                            root.createCollectionRequested();
                        }
                    }
                }

                Column {
                    id: listColumn
                    width: parent.width
                    spacing: 4
                    visible: !root.loading && root.errorMessage.length === 0 && root.collections.length > 0

                    Repeater {
                        id: collectionRepeaterItem
                        model: root.loading ? [] : root.collections
                        delegate: DesktopButton {
                            width: listColumn.width
                            text: modelData && modelData.name !== undefined ? String(modelData.name) : "Collection"
                            variant: "ghost"
                            size: "sm"
                            alignment: Text.AlignLeft
                            enabled: !root.saving
                            onClicked: root.chooseCollection(modelData && modelData.publicId ? modelData.publicId : "")
                        }
                    }
                }
            }

            DesktopText {
                width: parent.width
                visible: root.saveError.length > 0
                text: root.saveError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                width: parent.width
                spacing: 8
                visible: Number(root.meta.last_page) > 1

                DesktopButton {
                    id: previousButtonItem
                    text: "Previous"
                    size: "sm"
                    variant: "ghost"
                    enabled: root.page > 1 && !root.loading && !root.saving
                    onClicked: root.previousPage()
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.page + " / " + (Number(root.meta.last_page) || 1)
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: nextButtonItem
                    text: "Next"
                    size: "sm"
                    variant: "ghost"
                    enabled: root.page < (Number(root.meta.last_page) || 1) && !root.loading && !root.saving
                    onClicked: root.nextPage()
                }
            }

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    id: closeButtonItem
                    text: "Close"
                    variant: "ghost"
                    onClicked: root.close()
                }
            }
        }
    }
}
