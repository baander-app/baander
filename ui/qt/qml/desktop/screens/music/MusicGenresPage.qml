import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The genres of the library, which open the albums of a genre. An administrator can add one. */
FocusScope {
    id: page
    objectName: "musicGenresPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.genres"
    property string title: "Genres"
    property string subtitle: "Browse music by genre."

    readonly property var genres: genresRead.rows.filter(genre => genre.slug || genre.publicId)
        .sort((a, b) => String(a.name || "").localeCompare(String(b.name || "")))
    property bool createOpen: false
    property string newName: ""
    property string newSlug: ""
    property string newMbid: ""
    property string createError: ""
    readonly property alias createBusy: actions.busy
    property bool slugEditedByUser: false
    property bool autoUpdatingSlug: false

    readonly property bool isAdmin: page.auth !== null && page.auth.isAdmin === true

    readonly property alias read: genresRead
    readonly property alias cards: grid.cards
    readonly property alias stateView: stateView
    readonly property alias createButton: createButton
    readonly property alias createDialog: createDialog

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (stateView.visible) stateView.focusInitial();
        else page.forceActiveFocus();
    }

    function openCreate() {
        page.newName = "";
        page.newSlug = "";
        page.newMbid = "";
        page.createError = "";
        page.slugEditedByUser = false;
        page.autoUpdatingSlug = false;
        page.createOpen = true;
        createDialog.open();
    }

    function createGenre() {
        if (page.createBusy) return;
        page.createError = "";
        actions.call("genres.create", { name: page.newName, slug: page.newSlug, mbid: page.newMbid }, answer => {
            if (!answer.ok) {
                page.createError = answer.error;
                return;
            }
            createDialog.close();
            page.createOpen = false;
            genresRead.refresh();
        });
    }

    function openGenre(genre) {
        const slug = String(genre && (genre.slug || genre.name) ? (genre.slug || genre.name) : "");
        if (slug.length === 0) return;
        page.router.navigate("/music/albums?genre=" + encodeURIComponent(slug));
    }

    ClientRead {
        id: genresRead
        client: page.client
        name: "library.genres"
    }

    ClientActions {
        id: actions
        client: page.client
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 14

        DesktopPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopButton {
                id: createButton
                objectName: "musicGenresCreate"
                visible: page.isAdmin
                text: "Create"
                iconName: "plus"
                size: "sm"
                variant: "secondary"
                onClicked: page.openCreate()
            }
        }

        Item {
            width: parent.width
            height: Math.max(120, parent.height - y)

            MusicReadState {
                id: stateView
                anchors.fill: parent
                read: genresRead
                loadingText: "Loading genres…"
                emptyTitle: "No genres found"
                emptyDescription: "Genres appear when music with genre tags is scanned."
            }

            DesktopPageScrollArea {
                id: scroll
                anchors.fill: parent
                bleed: 8
                topPadding: 6
                visible: !stateView.visible
                router: page.router
                ready: !genresRead.loading

                DesktopCardGrid {
                    id: grid
                    width: parent.width
                    view: scroll.flickableItem
                    cellWidth: 200
                    cellHeight: DesktopTheme.scaled(84)
                    spacing: 14
                    items: page.genres
                    keyField: "slug"

                    ArrowGroup { page: scroll.flickableItem }

                    delegate: DesktopTile {
                        id: genreTile
                        readonly property var genre: JSON.parse(model.json)
                        objectName: "musicGenreCard-" + index
                        surface: DesktopTheme.color.secondary
                        hoveredSurface: DesktopTheme.color.hover
                        positionKey: String(genre.slug || genre.publicId)
                        accessibleName: String(genre.name || genre.slug || "Unknown")
                        onActivated: page.openGenre(genre)

                        DesktopText {
                            anchors.centerIn: parent
                            width: parent.width - 20
                            text: genreTile.accessibleName
                            typeRole: DesktopTheme.text.body
                            fontWeight: 500
                            color: DesktopTheme.color.foreground
                            horizontalAlignment: Text.AlignHCenter
                            elide: Text.ElideRight
                        }
                    }
                }
            }
        }
    }

    DesktopPopup {
        id: createDialog
        accessibleName: "Create genre"
        objectName: "musicCreateGenreDialog"
        parent: page
        modal: true
        focus: true
        padding: 20
        width: parent && parent.width > 0 ? Math.min(440, parent.width - 48) : 440
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        closePolicy: page.createBusy ? Popup.NoAutoClose : Popup.CloseOnEscape
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        function accept() { if (createGenreButton.enabled) page.createGenre(); }

        contentItem: Column {
            width: 400
            spacing: 10

            DesktopText {
                text: "Create Genre"
                heading: true
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.popoverForeground
            }

            DesktopTextField {
                id: nameField
                objectName: "musicCreateGenreName"
                width: parent.width
                label: "Name"
                placeholderText: "e.g. Jazz"
                text: page.newName
                readOnly: page.createBusy
                onTextChanged: {
                    page.newName = text;
                    if (!page.slugEditedByUser) {
                        page.autoUpdatingSlug = true;
                        actions.call("genres.slug", { name: text }, answer => page.newSlug = answer.ok ? answer.value.slug : "");
                        slugField.text = page.newSlug;
                        page.autoUpdatingSlug = false;
                    }
                }
                onAccepted: createDialog.accept()
            }

            DesktopTextField {
                id: slugField
                objectName: "musicCreateGenreSlug"
                width: parent.width
                label: "Slug"
                placeholderText: "auto-generated from name"
                text: page.newSlug
                readOnly: page.createBusy
                onTextChanged: {
                    page.newSlug = text;
                    if (!page.autoUpdatingSlug) page.slugEditedByUser = true;
                }
                onAccepted: createDialog.accept()
            }

            DesktopTextField {
                id: mbidField
                objectName: "musicCreateGenreMbid"
                width: parent.width
                label: "MusicBrainz ID"
                placeholderText: "optional"
                text: page.newMbid
                readOnly: page.createBusy
                onTextChanged: page.newMbid = text
                onAccepted: createDialog.accept()
            }

            DesktopErrorText {
                width: parent.width
                text: page.createError
                typeRole: DesktopTheme.text.caption
            }

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    text: "Cancel"
                    variant: "ghost"
                    onClicked: createDialog.close()
                }

                DesktopButton {
                    id: createGenreButton
                    text: page.createBusy ? "Creating..." : "Create"
                    variant: "primary"
                    enabled: !page.createBusy && page.newName.trim().length > 0 && page.newSlug.trim().length > 0
                    onClicked: page.createGenre()
                }
            }
        }
    }
}
