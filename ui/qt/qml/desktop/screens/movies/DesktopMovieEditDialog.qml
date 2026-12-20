import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Admin editor for a movie's metadata and poster/backdrop artwork. Metadata is saved in one PATCH;
 * artwork uploads and removals apply immediately through the movie artwork routes.
 */
DesktopDialog {
    id: root
    objectName: "movieEditDialog"
    title: "Edit movie"
    confirmText: root.saving ? "Saving…" : "Save"
    cancelText: "Cancel"
    danger: false

    property var api: null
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
    property var originalFields: ({})

    property bool saving: false
    property bool posterBusy: false
    property bool backdropBusy: false
    property string errorText: ""
    property string posterError: ""
    property string backdropError: ""
    property string noticeText: ""
    property string pendingArtworkKind: "poster"

    readonly property bool artworkBusy: root.posterBusy || root.backdropBusy
    readonly property string posterUrl: root.movie && root.movie.posterUrl ? String(root.movie.posterUrl) : ""
    readonly property string backdropUrl: root.movie && root.movie.backdropUrl ? String(root.movie.backdropUrl) : ""

    signal saved(var updatedMovie)
    signal movieUpdated(var updatedMovie)

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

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
        root.originalFields = fields;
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
        root.noticeText = "";
        root.pendingArtworkKind = "poster";
        root.open();
    }

    function reopen() {
        Qt.callLater(function() {
            if (!root.opened) root.open();
        });
    }

    function buildSaveRequest() {
        const original = root.originalFields || {};
        const payload = {};
        const clearFields = [];
        const title = root.editTitle.trim();
        if (title.length === 0) return { error: "Title cannot be empty." };
        if (title !== fieldText(original.title).trim()) payload.title = title;

        const yearText = root.editYear.trim();
        if (yearText !== fieldText(original.year).trim()) {
            if (yearText.length === 0) {
                clearFields.push("year");
            } else if (!/^\d+$/.test(yearText)) {
                return { error: "Year must be a whole number." };
            } else {
                payload.year = Number(yearText);
            }
        }

        const runtimeText = root.editRuntime.trim();
        if (runtimeText !== fieldText(original.runtime).trim()) {
            if (runtimeText.length === 0) {
                clearFields.push("runtime");
            } else if (!/^\d+$/.test(runtimeText)) {
                return { error: "Runtime must be a whole number of minutes." };
            } else {
                payload.runtime = Number(runtimeText);
            }
        }

        const ratingText = root.editRating.trim();
        if (ratingText !== fieldText(original.rating).trim()) {
            if (ratingText.length === 0) {
                clearFields.push("rating");
            } else {
                const rating = Number(ratingText);
                if (!isFinite(rating) || rating < 0 || rating > 10) {
                    return { error: "Rating must be a number from 0 to 10." };
                }
                payload.rating = rating;
            }
        }

        const languageText = root.editLanguage.trim();
        if (languageText !== fieldText(original.language).trim()) {
            if (languageText.length === 0) clearFields.push("originalLanguage");
            else payload.originalLanguage = languageText;
        }

        const releaseDateText = root.editReleaseDate.trim();
        if (releaseDateText !== fieldText(original.releaseDate).trim()) {
            if (releaseDateText.length === 0) {
                clearFields.push("releaseDate");
            } else if (!/^\d{4}-\d{2}-\d{2}$/.test(releaseDateText)
                       || Number.isNaN(Date.parse(releaseDateText + "T00:00:00Z"))
                       || new Date(releaseDateText + "T00:00:00Z").toISOString().slice(0, 10) !== releaseDateText) {
                return { error: "Release date must be a valid YYYY-MM-DD date." };
            } else {
                payload.releaseDate = releaseDateText;
            }
        }

        const textFields = [
            { key: "summary", label: "Summary" },
            { key: "overview", label: "Overview" },
            { key: "tagline", label: "Tagline" }
        ];
        for (let i = 0; i < textFields.length; ++i) {
            const field = textFields[i];
            const current = field.key === "summary" ? root.editSummary
                : (field.key === "overview" ? root.editOverview : root.editTagline);
            const value = String(current).trim();
            if (value === fieldText(original[field.key]).trim()) continue;
            if (value.length === 0) clearFields.push(field.key);
            else payload[field.key] = value;
        }

        if (clearFields.length > 0) payload.clearFields = clearFields;
        return { payload: payload, clearFields: clearFields, error: "" };
    }

    function save() {
        if (root.saving) return;
        if (!root.api || typeof root.api.patch !== "function") {
            root.errorText = "The API is not available.";
            root.reopen();
            return;
        }
        const request = root.buildSaveRequest();
        if (request.error) {
            root.errorText = request.error;
            root.reopen();
            return;
        }
        if (Object.keys(request.payload).length === 0) return;
        const id = root.savedMovieId;
        if (id.length === 0) {
            root.errorText = "This movie has no public ID.";
            root.reopen();
            return;
        }
        root.saving = true;
        root.errorText = "";
        root.api.patch("/api/movies/" + encodeURIComponent(id), request.payload, function(response) {
            root.saving = false;
            if (!response || response.ok !== true) {
                root.errorText = root.apiError(response, "Could not save the movie.");
                root.reopen();
                return;
            }
            const updated = response.data && response.data.data ? response.data.data : response.data;
            if (!updated || typeof updated !== "object") {
                root.errorText = "The server returned no updated movie.";
                root.reopen();
                return;
            }
            root.saved(updated);
        });
    }

    function chooseArtwork(kind) {
        root.pendingArtworkKind = kind;
        artworkFileDialog.title = kind === "backdrop" ? "Choose backdrop" : "Choose poster";
        artworkFileDialog.open();
    }

    function artworkUpdated(kind, url) {
        const updated = Object.assign({}, root.movie || {});
        if (kind === "poster") updated.posterUrl = url;
        else updated.backdropUrl = url;
        const locks = Array.isArray(updated.lockedFields) ? updated.lockedFields.slice() : [];
        const field = kind === "poster" ? "posterUrl" : "backdropUrl";
        if (locks.indexOf(field) < 0) locks.push(field);
        updated.lockedFields = locks;
        root.movieUpdated(updated);
    }

    function uploadArtwork(kind, fileUrl) {
        if (root.artworkBusy) return;
        if (!root.api || typeof root.api.upload !== "function") {
            if (kind === "poster") root.posterError = "The API is not available.";
            else root.backdropError = "The API is not available.";
            return;
        }
        const id = root.savedMovieId;
        if (id.length === 0) return;
        if (kind === "poster") {
            root.posterBusy = true;
            root.posterError = "";
        } else {
            root.backdropBusy = true;
            root.backdropError = "";
        }
        root.api.upload("/api/movies/" + encodeURIComponent(id) + "/artwork/" + encodeURIComponent(kind),
                        "image", fileUrl, function(response) {
            if (kind === "poster") root.posterBusy = false;
            else root.backdropBusy = false;
            if (!response || response.ok !== true) {
                const message = root.apiError(response, "Could not upload the image.");
                if (kind === "poster") root.posterError = message;
                else root.backdropError = message;
                return;
            }
            const data = response.data && response.data.data ? response.data.data : response.data;
            const url = data && data.url ? String(data.url) : "";
            if (url.length === 0) {
                if (kind === "poster") root.posterError = "The server returned no image URL.";
                else root.backdropError = "The server returned no image URL.";
                return;
            }
            root.artworkUpdated(kind, url);
        });
    }

    function removeArtwork(kind) {
        if (root.artworkBusy) return;
        if (!root.api || typeof root.api.remove !== "function") {
            if (kind === "poster") root.posterError = "The API is not available.";
            else root.backdropError = "The API is not available.";
            return;
        }
        const id = root.savedMovieId;
        if (id.length === 0) return;
        if (kind === "poster") {
            root.posterBusy = true;
            root.posterError = "";
        } else {
            root.backdropBusy = true;
            root.backdropError = "";
        }
        root.api.remove("/api/movies/" + encodeURIComponent(id) + "/artwork/" + encodeURIComponent(kind), {}, function(response) {
            if (kind === "poster") root.posterBusy = false;
            else root.backdropBusy = false;
            if (!response || response.ok !== true) {
                const message = root.apiError(response, "Could not remove the image.");
                if (kind === "poster") root.posterError = message;
                else root.backdropError = message;
                return;
            }
            root.artworkUpdated(kind, null);
        });
    }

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
