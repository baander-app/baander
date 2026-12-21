import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Video matching reviews with kind/library/reason filters and the review dialog. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var libraries: []
    property bool librariesLoading: false
    property string librariesError: ""
    property string kindFilter: ""
    property string libraryFilter: ""
    property string reasonFilter: ""

    property var reviews: []
    property var pausedProviders: []
    property string nextCursor: ""
    property bool hasNextPage: false
    property bool loading: false
    property string errorText: ""
    property string loadMoreError: ""

    property alias videoMatchDialog: videoMatchDialog
    property alias kindCombo: kindCombo
    property alias libraryCombo: libraryCombo
    property alias reasonCombo: reasonCombo
    property alias refreshButton: refreshButton
    property alias loadMoreButton: loadMoreButton
    property alias reviewRepeater: reviewRepeater

    readonly property var reviewReasons: [
        { value: "no_candidates", label: "No candidates found" },
        { value: "low_score", label: "Best score too low" },
        { value: "close_runner_up", label: "Runner-up scores too close" },
        { value: "duplicate_in_library", label: "Duplicate in library" },
        { value: "duplicate_file", label: "Duplicate file" },
        { value: "episode_collision", label: "Episode collision" },
        { value: "name_disagreement", label: "Filename disagrees with episode" },
        { value: "assignment_reset", label: "Assignment needs review after rematch" },
        { value: "ordering_unavailable", label: "Episode ordering unavailable" },
        { value: "login_failed", label: "Provider login failed" },
        { value: "unavailable", label: "Provider unavailable" },
        { value: "provider_paused", label: "Provider matching paused" },
        { value: "refused", label: "Provider refused request" }
    ]

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function reasonLabel(reason) {
        for (let i = 0; i < root.reviewReasons.length; ++i) {
            if (root.reviewReasons[i].value === reason) return root.reviewReasons[i].label;
        }
        return String(reason || "");
    }

    function kindLabel(kind) {
        if (kind === "series") return "Series";
        if (kind === "movie") return "Movie";
        return "File";
    }

    function formatTimestamp(iso) {
        if (!iso) return "";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
    }

    function loadLibraries() {
        if (!root.api) {
            root.librariesError = "Libraries could not be loaded.";
            root.librariesLoading = false;
            return;
        }
        root.librariesLoading = true;
        root.librariesError = "";
        root.api.get("/api/libraries", function(response) {
            root.librariesLoading = false;
            if (!response || !response.ok) {
                root.librariesError = root.apiError(response, "Libraries could not be loaded.");
                return;
            }
            const data = response.data && response.data.data !== undefined ? response.data.data : [];
            root.libraries = Array.isArray(data) ? data : [];
        });
    }

    function reloadReviews() {
        root.nextCursor = "";
        root.reviews = [];
        root.pausedProviders = [];
        root.hasNextPage = false;
        root.loadMoreError = "";
        root.fetchReviews("", true);
    }

    function loadMore() {
        if (root.loading || !root.hasNextPage || root.nextCursor.length === 0) return;
        root.fetchReviews(root.nextCursor, false);
    }

    function fetchReviews(cursor, reset) {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        const query = { limit: 50 };
        if (cursor.length > 0) query.cursor = cursor;
        if (root.kindFilter.length > 0) query.kind = root.kindFilter;
        if (root.libraryFilter.length > 0) query.library = root.libraryFilter;
        if (root.reasonFilter.length > 0) query.reason = root.reasonFilter;
        root.loading = true;
        if (reset) root.errorText = "";
        root.loadMoreError = "";
        root.api.getWithQuery("/api/admin/video-matches/reviews", query, function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                if (reset) {
                    root.reviews = [];
                    root.errorText = root.apiError(response, "Video reviews could not be loaded.");
                } else {
                    root.loadMoreError = "More video reviews could not be loaded. Try again.";
                }
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data) {
                root.errorText = "The video review response has no data.";
                return;
            }
            const items = Array.isArray(data.items) ? data.items : [];
            root.reviews = reset ? items : root.reviews.concat(items);
            root.nextCursor = data.nextCursor !== null && data.nextCursor !== undefined ? String(data.nextCursor) : "";
            root.hasNextPage = data.hasNextPage === true;
            root.pausedProviders = Array.isArray(data.pausedProviders) ? data.pausedProviders : [];
        });
    }

    function setKind(value) {
        if (root.kindFilter === value) return;
        root.kindFilter = value;
        root.reloadReviews();
    }

    function setLibrary(value) {
        if (root.libraryFilter === value) return;
        root.libraryFilter = value;
        root.reloadReviews();
    }

    function setReason(value) {
        if (root.reasonFilter === value) return;
        root.reasonFilter = value;
        root.reloadReviews();
    }

    function openReview(review) {
        if (!review) return;
        root.videoMatchDialog.api = root.api;
        root.videoMatchDialog.openWith(review);
    }

    Component.onCompleted: {
        loadLibraries();
        reloadReviews();
    }

    ColumnLayout {
        anchors.fill: parent
        spacing: 10

        DesktopText {
            Layout.fillWidth: true
            text: "Video reviews"
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
        }

        Flow {
            Layout.fillWidth: true
            spacing: 8

            DesktopComboBox {
                id: kindCombo
                objectName: "videoReviewKindFilter"
                width: Math.min(150, parent.width)
                label: "Kind"
                options: [
                    { label: "All kinds", value: "" },
                    { label: "Series", value: "series" },
                    { label: "Movie", value: "movie" },
                    { label: "File", value: "file" }
                ]
                value: root.kindFilter
                onOptionSelected: function(optionValue) { root.setKind(optionValue) }
            }

            DesktopComboBox {
                id: libraryCombo
                objectName: "videoReviewLibraryFilter"
                width: Math.min(210, parent.width)
                label: "Library"
                options: {
                    const items = [{ label: "All libraries", value: "" }];
                    for (let i = 0; i < root.libraries.length; ++i) {
                        const lib = root.libraries[i];
                        if (lib.type === "movie" || lib.type === "tv_show") {
                            items.push({ label: String(lib.name || ""), value: String(lib.publicId) });
                        }
                    }
                    return items;
                }
                value: root.libraryFilter
                enabled: !root.librariesLoading
                onOptionSelected: function(optionValue) { root.setLibrary(optionValue) }
            }

            DesktopComboBox {
                id: reasonCombo
                objectName: "videoReviewReasonFilter"
                width: Math.min(240, parent.width)
                label: "Reason"
                options: {
                    const items = [{ label: "All reasons", value: "" }];
                    for (let i = 0; i < root.reviewReasons.length; ++i) {
                        items.push({ label: root.reviewReasons[i].label, value: root.reviewReasons[i].value });
                    }
                    return items;
                }
                value: root.reasonFilter
                onOptionSelected: function(optionValue) { root.setReason(optionValue) }
            }

            DesktopButton {
                id: refreshButton
                objectName: "videoReviewsRefreshButton"
                text: root.loading ? "Loading..." : "Refresh"
                size: "sm"
                variant: "outline"
                enabled: !root.loading
                onClicked: root.reloadReviews()
            }
        }

        RowLayout {
            Layout.fillWidth: true
            spacing: 8
            visible: root.librariesError.length > 0
            DesktopText {
                Layout.fillWidth: true
                Layout.minimumWidth: 0
                text: root.librariesError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
            DesktopButton {
                Layout.alignment: Qt.AlignTop
                text: "Retry libraries"
                size: "sm"
                variant: "ghost"
                onClicked: root.loadLibraries()
            }
        }

        DesktopText {
            Layout.fillWidth: true
            visible: root.pausedProviders.length > 0
            text: {
                if (root.pausedProviders.length === 0) return "";
                const parts = [];
                for (let i = 0; i < root.pausedProviders.length; ++i) {
                    const entry = root.pausedProviders[i];
                    parts.push(String(entry.provider) + " until " + root.formatTimestamp(entry.retryAt));
                }
                return "Matching is paused for " + parts.join(", ") + ".";
            }
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.warning
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            Layout.fillWidth: true
            visible: root.loading && root.reviews.length === 0
            text: "Loading video reviews…"
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            Layout.fillWidth: true
            visible: !root.loading && root.errorText.length === 0 && root.reviews.length === 0
            text: "No video files or titles need review for these filters."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        RowLayout {
            Layout.fillWidth: true
            spacing: 8
            visible: root.errorText.length > 0
            DesktopText {
                Layout.fillWidth: true
                Layout.minimumWidth: 0
                text: root.errorText
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
            DesktopButton {
                Layout.alignment: Qt.AlignTop
                text: "Retry video reviews"
                size: "sm"
                variant: "ghost"
                enabled: !root.loading
                onClicked: root.reloadReviews()
            }
        }

        DesktopText {
            Layout.fillWidth: true
            visible: root.loadMoreError.length > 0
            text: root.loadMoreError
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopScrollArea {
            Layout.fillWidth: true
            Layout.fillHeight: true
            Layout.minimumHeight: 140
            visible: root.reviews.length > 0

            Column {
                width: parent.width
                spacing: 6
                bottomPadding: 12

                Repeater {
                    id: reviewRepeater
                    model: root.reviews
                    delegate: Rectangle {
                        readonly property var review: modelData
                        width: parent.width
                        height: reviewColumn.implicitHeight + 20
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.card
                        border.color: DesktopTheme.color.border
                        border.width: 1

                        Column {
                            id: reviewColumn
                            x: 10
                            y: 10
                            width: parent.width - 20
                            spacing: 4

                            Row {
                                width: parent.width
                                spacing: 8

                                Column {
                                    width: parent.width - reviewButton.width - 8
                                    spacing: 2

                                    DesktopText {
                                        width: parent.width
                                        text: String(review.title || "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        visible: review.path !== null && review.path !== undefined && String(review.path).length > 0
                                        text: review.path ? String(review.path) : ""
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideMiddle
                                    }
                                }

                                DesktopButton {
                                    id: reviewButton
                                    objectName: "videoReviewButton-" + String(review.kind || "") + "-" + String(review.publicId || "")
                                    text: "Review"
                                    size: "sm"
                                    variant: "outline"
                                    onClicked: root.openReview(review)
                                }
                            }

                            DesktopText {
                                width: parent.width
                                text: root.kindLabel(review.kind) + " · " + String(review.libraryName || "")
                                    + " · " + root.reasonLabel(review.reason)
                                    + " · " + root.formatTimestamp(review.checkedAt)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }
                    }
                }
            }
        }

        DesktopButton {
            id: loadMoreButton
            objectName: "videoReviewsLoadMoreButton"
            visible: root.hasNextPage
            text: root.loading ? "Loading..." : "Load more video reviews"
            size: "sm"
            variant: "outline"
            enabled: !root.loading
            onClicked: root.loadMore()
        }
    }

    VideoMatchDialog {
        id: videoMatchDialog
        api: root.api
    }
}
