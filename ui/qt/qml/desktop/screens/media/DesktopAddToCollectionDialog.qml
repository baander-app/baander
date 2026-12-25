import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Chooses one of the member's personal movie collections and adds the movie to it. */
DesktopPopup {
    id: root
    accessibleName: "Add to collection"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string movieId: ""
    property string movieTitle: ""
    property string saveError: ""

    readonly property alias collections: collectionsRead.rows
    readonly property alias loading: collectionsRead.loading
    readonly property alias errorMessage: collectionsRead.errorMessage
    readonly property alias saving: actions.busy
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

    function openFor(id, title) {
        root.movieId = String(id || "");
        root.movieTitle = String(title || "");
        root.saveError = "";
        collectionsRead.page = 1;
        root.open();
    }

    function chooseCollection(collectionId) {
        if (root.saving) return;
        root.saveError = "";
        const id = String(collectionId || "");
        actions.call("movies.addToCollection", { collectionId: id, movieId: root.movieId }, answer => {
            if (!answer.ok) {
                root.saveError = answer.error;
                return;
            }
            root.added(id);
            root.close();
        });
    }

    contentItem: FocusScope {
        id: content
        focus: true
        implicitHeight: contentColumn.implicitHeight
        width: root.availableWidth

        ClientRead {
            id: collectionsRead
            client: root.client
            name: "movies.collections"
            parameters: ({ limit: 20 })
            active: root.opened
        }

        ClientActions {
            id: actions
            client: root.client
        }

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
                        onClicked: collectionsRead.retry()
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
                visible: collectionsRead.pages > 1

                DesktopButton {
                    id: previousButtonItem
                    text: "Previous"
                    size: "sm"
                    variant: "ghost"
                    enabled: collectionsRead.page > 1 && !root.loading && !root.saving
                    onClicked: collectionsRead.page -= 1
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: collectionsRead.page + " / " + collectionsRead.pages
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopButton {
                    id: nextButtonItem
                    text: "Next"
                    size: "sm"
                    variant: "ghost"
                    enabled: collectionsRead.page < collectionsRead.pages && !root.loading && !root.saving
                    onClicked: collectionsRead.page += 1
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
