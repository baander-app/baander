import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Admin editor for a movie's metadata, which is saved at once, and its poster and backdrop, which change immediately. */
DesktopDialog {
    id: root
    objectName: "movieEditDialog"
    title: "Edit movie"
    confirmText: root.saving ? "Saving…" : "Save"
    cancelText: "Cancel"
    danger: false

    property var client: null
    property var movie: null
    property string savedMovieId: ""

    property string editTitle: ""
    property string editYear: ""
    property string editRuntime: ""
    property string editRating: ""
    property string editLanguage: ""
    property string editReleaseDate: ""
    property string editTagline: ""
    property string editSummary: ""
    property string editOverview: ""
    /** The movie as it was when the dialog opened. */
    property var original: ({})

    property bool saving: false
    property bool posterBusy: false
    property bool backdropBusy: false
    property string errorText: ""
    property string posterError: ""
    property string backdropError: ""
    property string pendingArtworkKind: "poster"

    readonly property bool artworkBusy: root.posterBusy || root.backdropBusy
    readonly property string posterUrl: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
    readonly property string backdropUrl: root.movie && root.movie.backdropUrl ? String(root.movie.backdropUrl) : ""

    signal saved(var updatedMovie)
    signal movieUpdated(var updatedMovie)

    function fieldText(value) {
        if (value === null || value === undefined) return "";
        return String(value);
    }

    function fieldsFromMovie(movie) {
        return {
            title: fieldText(movie ? movie.title : ""),
            year: fieldText(movie ? movie.year : ""),
            runtime: fieldText(movie ? movie.runtime : ""),
            rating: fieldText(movie ? movie.rating : ""),
            language: fieldText(movie ? movie.originalLanguage : ""),
            releaseDate: fieldText(movie ? movie.releaseDate : ""),
            tagline: fieldText(movie ? movie.tagline : ""),
            summary: fieldText(movie ? movie.summary : ""),
            overview: fieldText(movie ? movie.overview : "")
        };
    }

    function openFor(movieItem) {
        const fields = fieldsFromMovie(movieItem);
        root.savedMovieId = movieItem && movieItem.publicId ? String(movieItem.publicId) : "";
        root.original = movieItem || {};
        root.editTitle = fields.title;
        root.editYear = fields.year;
        root.editRuntime = fields.runtime;
        root.editRating = fields.rating;
        root.editLanguage = fields.language;
        root.editReleaseDate = fields.releaseDate;
        root.editTagline = fields.tagline;
        root.editSummary = fields.summary;
        root.editOverview = fields.overview;
        root.saving = false;
        root.posterBusy = false;
        root.backdropBusy = false;
        root.errorText = "";
        root.posterError = "";
        root.backdropError = "";
        root.pendingArtworkKind = "poster";
        root.open();
    }

    function reopen() {
        Qt.callLater(function() {
            if (!root.opened) root.open();
        });
    }

    function save() {
        if (root.saving) return;
        root.saving = true;
        root.errorText = "";
        const edited = {
            title: root.editTitle, year: root.editYear, runtime: root.editRuntime, rating: root.editRating,
            originalLanguage: root.editLanguage, releaseDate: root.editReleaseDate, tagline: root.editTagline,
            summary: root.editSummary, overview: root.editOverview
        };
        actions.call("movies.update", { movieId: root.savedMovieId, movie: root.original, edited: edited }, result => {
            root.saving = false;
            if (!result.ok) {
                root.errorText = result.error;
                root.reopen();
            } else if (result.value !== null) {
                root.saved(result.value);
            }
        });
    }

    function chooseArtwork(kind) {
        root.pendingArtworkKind = kind;
        artworkFileDialog.title = kind === "backdrop" ? "Choose backdrop" : "Choose poster";
        artworkFileDialog.open();
    }

    function uploadArtwork(kind, fileUrl) {
        root.changeArtwork(kind, (parameters, done) => actions.upload("movies.setArtwork", parameters, fileUrl, done));
    }

    function removeArtwork(kind) {
        root.changeArtwork(kind, (parameters, done) => actions.call("movies.removeArtwork", parameters, done));
    }

    function changeArtwork(kind, request) {
        if (root.artworkBusy) return;
        root.showArtworkStep(kind, true, "");
        request({ movieId: root.savedMovieId, kind: kind, movie: root.movie }, result => {
            root.showArtworkStep(kind, false, result.error);
            if (result.ok) root.movieUpdated(result.value);
        });
    }

    function showArtworkStep(kind, busy, error) {
        if (kind === "poster") {
            root.posterBusy = busy;
            root.posterError = error;
        } else {
            root.backdropBusy = busy;
            root.backdropError = error;
        }
    }

    ClientActions { id: actions; client: root.client }

    Binding {
        target: root.confirmButton
        property: "enabled"
        value: !root.saving && !root.artworkBusy
    }

    contentComponent: Component {
        ScrollView {
            id: editorScroll
            objectName: "movieEditScroll"
            width: parent.width
            height: Math.min(560, formColumn.implicitHeight)
            clip: true
            ScrollBar.horizontal.policy: ScrollBar.AlwaysOff

            Column {
                id: formColumn
                width: editorScroll.availableWidth
                spacing: 10

                DesktopText {
                    id: errorLabelItem
                    width: parent.width
                    visible: text.length > 0
                    text: root.errorText
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    id: noticeLabelItem
                    width: parent.width
                    text: "Edited metadata is locked against automatic updates. Artwork changes apply immediately."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopTextField {
                    id: titleField
                    objectName: "movieEditTitle"
                    width: parent.width
                    label: "Title"
                    text: root.editTitle
                    enabled: !root.saving
                    onTextChanged: if (text !== root.editTitle) root.editTitle = text
                }

                Row {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: yearField
                        objectName: "movieEditYear"
                        width: (parent.width - parent.spacing) / 2
                        label: "Year"
                        placeholderText: "1965"
                        inputMethodHints: Qt.ImhDigitsOnly
                        text: root.editYear
                        enabled: !root.saving
                        onTextChanged: if (text !== root.editYear) root.editYear = text
                    }

                    DesktopTextField {
                        id: runtimeField
                        objectName: "movieEditRuntime"
                        width: (parent.width - parent.spacing) / 2
                        label: "Runtime (min)"
                        placeholderText: "120"
                        inputMethodHints: Qt.ImhDigitsOnly
                        text: root.editRuntime
                        enabled: !root.saving
                        onTextChanged: if (text !== root.editRuntime) root.editRuntime = text
                    }
                }

                Row {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: ratingField
                        objectName: "movieEditRating"
                        width: (parent.width - parent.spacing) / 2
                        label: "Rating (0–10)"
                        placeholderText: "7.5"
                        text: root.editRating
                        enabled: !root.saving
                        onTextChanged: if (text !== root.editRating) root.editRating = text
                    }

                    DesktopTextField {
                        id: languageField
                        objectName: "movieEditLanguage"
                        width: (parent.width - parent.spacing) / 2
                        label: "Original language"
                        placeholderText: "en"
                        text: root.editLanguage
                        enabled: !root.saving
                        onTextChanged: if (text !== root.editLanguage) root.editLanguage = text
                    }
                }

                DesktopTextField {
                    id: releaseDateField
                    objectName: "movieEditReleaseDate"
                    width: parent.width
                    label: "Release date"
                    placeholderText: "YYYY-MM-DD"
                    text: root.editReleaseDate
                    enabled: !root.saving
                    onTextChanged: if (text !== root.editReleaseDate) root.editReleaseDate = text
                }

                DesktopTextField {
                    id: taglineField
                    objectName: "movieEditTagline"
                    width: parent.width
                    label: "Tagline"
                    text: root.editTagline
                    enabled: !root.saving
                    onTextChanged: if (text !== root.editTagline) root.editTagline = text
                }

                DesktopTextArea {
                    id: summaryField
                    objectName: "movieEditSummary"
                    width: parent.width
                    label: "Summary"
                    text: root.editSummary
                    enabled: !root.saving
                    onTextChanged: if (text !== root.editSummary) root.editSummary = text
                }

                DesktopTextArea {
                    id: overviewField
                    objectName: "movieEditOverview"
                    width: parent.width
                    label: "Overview"
                    text: root.editOverview
                    enabled: !root.saving
                    onTextChanged: if (text !== root.editOverview) root.editOverview = text
                }

                DesktopText {
                    width: parent.width
                    text: "Artwork"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.foreground
                }

                Row {
                    width: parent.width
                    spacing: 12

                    Column {
                        width: (parent.width - parent.spacing) / 2
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: "Poster"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        Rectangle {
                            width: parent.width
                            height: 168
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.muted
                            clip: true

                            DesktopArtwork {
                                anchors.fill: parent
                                source: root.posterUrl
                                iconName: "movies"
                                iconSize: 30
                            }
                        }

                        Row {
                            spacing: 6

                            DesktopButton {
                                id: posterUploadButton
                                objectName: "movieEditPosterUpload"
                                text: root.posterBusy ? "Uploading…" : (root.posterUrl.length > 0 ? "Change" : "Upload")
                                Accessible.name: "Poster: " + text
                                variant: "secondary"
                                size: "sm"
                                enabled: !root.artworkBusy && !root.saving
                                onClicked: root.chooseArtwork("poster")
                            }

                            DesktopButton {
                                id: posterRemoveButton
                                objectName: "movieEditPosterRemove"
                                visible: root.posterUrl.length > 0
                                text: "Remove"
                                Accessible.name: "Remove the poster"
                                variant: "ghost"
                                size: "sm"
                                enabled: !root.artworkBusy && !root.saving
                                onClicked: root.removeArtwork("poster")
                            }
                        }

                        DesktopText {
                            id: posterErrorItem
                            objectName: "movieEditPosterError"
                            width: parent.width
                            visible: text.length > 0
                            text: root.posterError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: (parent.width - parent.spacing) / 2
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: "Backdrop"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        Rectangle {
                            width: parent.width
                            height: 168
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.muted
                            clip: true

                            DesktopArtwork {
                                anchors.fill: parent
                                source: root.backdropUrl
                                iconName: "movies"
                                iconSize: 30
                            }
                        }

                        Row {
                            spacing: 6

                            DesktopButton {
                                id: backdropUploadButton
                                objectName: "movieEditBackdropUpload"
                                text: root.backdropBusy ? "Uploading…" : (root.backdropUrl.length > 0 ? "Change" : "Upload")
                                Accessible.name: "Backdrop: " + text
                                variant: "secondary"
                                size: "sm"
                                enabled: !root.artworkBusy && !root.saving
                                onClicked: root.chooseArtwork("backdrop")
                            }

                            DesktopButton {
                                id: backdropRemoveButton
                                objectName: "movieEditBackdropRemove"
                                visible: root.backdropUrl.length > 0
                                text: "Remove"
                                Accessible.name: "Remove the backdrop"
                                variant: "ghost"
                                size: "sm"
                                enabled: !root.artworkBusy && !root.saving
                                onClicked: root.removeArtwork("backdrop")
                            }
                        }

                        DesktopText {
                            id: backdropErrorItem
                            objectName: "movieEditBackdropError"
                            width: parent.width
                            visible: text.length > 0
                            text: root.backdropError
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }
                }
            }
        }
    }

    FileDialog {
        id: artworkFileDialog
        title: "Choose poster"
        nameFilters: ["Images (*.jpg *.jpeg *.png *.webp)"]
        onAccepted: root.uploadArtwork(root.pendingArtworkKind, selectedFile)
    }

    onAccepted: root.save()
}
