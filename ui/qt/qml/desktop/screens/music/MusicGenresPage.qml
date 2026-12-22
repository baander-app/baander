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
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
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
    property bool createBusy: false
    property bool slugEditedByUser: false
    property bool autoUpdatingSlug: false

    readonly property bool isAdmin: {
        const value = page.auth;
        if (!value) return false;
        if (value.isAdmin === true || value.admin === true) return true;
        const roles = value.roles !== undefined ? value.roles : value.memberRoles;
        if (roles && roles.length !== undefined) {
            for (let i = 0; i < roles.length; ++i) {
                if (/admin/i.test(String(roles[i]))) return true;
            }
        }
        return false;
    }

    readonly property alias read: genresRead
    readonly property alias cards: cards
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

    function slugFromName(name) {
        return String(name || "").toLowerCase().trim()
            .replace(/[^a-z0-9]+/g, "-")
            .replace(/^-+|-+$/g, "");
    }

    function openCreate() {
        page.newName = "";
        page.newSlug = "";
        page.newMbid = "";
        page.createError = "";
        page.createBusy = false;
        page.slugEditedByUser = false;
        page.autoUpdatingSlug = false;
        page.createOpen = true;
        createDialog.open();
    }

    function createGenre() {
        const name = page.newName.trim();
        const slug = page.newSlug.trim();
        if (name.length === 0 || slug.length === 0) {
            page.createError = "Name and slug are required.";
            return;
        }
        if (page.createBusy) return;
        page.createBusy = true;
        page.createError = "";
        const body = { name: name, slug: slug };
        if (page.newMbid.trim().length > 0) body.mbid = page.newMbid.trim();
        helper.post("/api/genres/", body, function(response) {
            page.createBusy = false;
            if (!helper.ok(response)) {
                page.createError = helper.errorMessage(response, "Failed to create genre.");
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

    Component.onCompleted: genresRead.load()

    MusicApi { id: helper; api: page.api }

    DesktopLiveRead {
        id: genresRead
        api: page.api
        path: "/api/genres/"
        families: ["catalog"]
        failure: "Could not load genres."
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 14

        MusicPageHeader {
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
            height: Math.max(120, parent.height - 48)

            MusicReadState {
                id: stateView
                anchors.fill: parent
                read: genresRead
                loadingText: "Loading genres…"
                emptyTitle: "No genres found"
                emptyDescription: "Genres appear when music with genre tags is scanned."
            }

            DesktopPageScrollArea {
                anchors.fill: parent
                visible: !stateView.visible
                router: page.router
                ready: !genresRead.loading

                Flow {
                    objectName: "musicGenresFlow"
                    width: parent.width
                    spacing: 14

                    Repeater {
                        id: cards
                        model: DesktopRowModel {
                            items: page.genres
                            keyField: "slug"
                        }

                        delegate: FocusScope {
                            readonly property var genre: JSON.parse(model.json)
                            readonly property string positionKey: String(genre.slug || genre.publicId)
                            objectName: "musicGenreCard-" + index
                            width: 200
                            height: 84
                            activeFocusOnTab: true

                            Rectangle {
                                anchors.fill: parent
                                radius: DesktopTheme.radius.lg
                                color: cardMouse.containsMouse ? DesktopTheme.color.card : DesktopTheme.color.secondary
                                border.width: parent.activeFocus ? DesktopTheme.focus.ringWidth : 1
                                border.color: parent.activeFocus ? DesktopTheme.focus.ringColor : DesktopTheme.color.border
                            }

                            DesktopText {
                                anchors.centerIn: parent
                                width: parent.width - 20
                                text: String(genre.name || genre.slug || "Unknown")
                                typeRole: DesktopTheme.text.body
                                fontWeight: 500
                                color: DesktopTheme.color.foreground
                                horizontalAlignment: Text.AlignHCenter
                                elide: Text.ElideRight
                            }

                            MouseArea {
                                id: cardMouse
                                anchors.fill: parent
                                hoverEnabled: true
                                cursorShape: Qt.PointingHandCursor
                                onClicked: {
                                    parent.forceActiveFocus();
                                    page.openGenre(genre);
                                }
                            }

                            Keys.onPressed: function(event) {
                                if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter || event.key === Qt.Key_Space) {
                                    page.openGenre(genre);
                                    event.accepted = true;
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    Popup {
        id: createDialog
        objectName: "musicCreateGenreDialog"
        parent: page
        modal: true
        focus: true
        padding: 20
        width: parent && parent.width > 0 ? Math.min(440, parent.width - 48) : 440
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutside
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: Column {
            width: 400
            spacing: 10

            DesktopText {
                text: "Create Genre"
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
                        page.newSlug = page.slugFromName(text);
                        slugField.text = page.newSlug;
                        page.autoUpdatingSlug = false;
                    }
                }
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
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    text: "Cancel"
                    variant: "ghost"
                    onClicked: createDialog.close()
                }

                DesktopButton {
                    text: page.createBusy ? "Creating..." : "Create"
                    variant: "primary"
                    enabled: !page.createBusy && page.newName.trim().length > 0 && page.newSlug.trim().length > 0
                    onClicked: page.createGenre()
                }
            }
        }
    }
}
