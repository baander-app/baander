import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Person profile with biography facts, credit-kind tabs, credit search and paging from
 * `GET /api/people/{publicId}` and `/api/people/{publicId}/credits`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "people.person"
    property string title: root.displayTitle

    property var person: null
    property bool profileLoading: false
    property string profileError: ""
    property bool notFound: false
    property var credits: []
    property var creditsMeta: ({})
    property bool creditsLoading: false
    property string creditsError: ""
    property int creditsPage: 1
    property string creditsKind: ""
    property string queryText: ""

    readonly property string personId: root.param("publicId")
    readonly property var kinds: [
        { key: "movie", label: "Movies", countField: "movieCount" },
        { key: "series", label: "TV series", countField: "seriesCount" },
        { key: "episode", label: "Episodes", countField: "episodeCount" },
        { key: "song", label: "Songs", countField: "songCount" },
        { key: "album", label: "Albums", countField: "albumCount" }
    ]
    readonly property string displayTitle: root.notFound ? "Person not found"
        : (root.person && root.person.name ? String(root.person.name) : "Person")
    readonly property var kindTabs: root.buildKindTabs()
    readonly property var facts: root.buildFacts()
    readonly property bool profileEmpty: !root.profileLoading && root.profileError.length === 0
        && (root.notFound || root.person === null)
    readonly property int totalPages: Math.max(1, Number(root.creditsMeta && root.creditsMeta.last_page) || 1)
    readonly property int currentPage: Number(root.creditsMeta && root.creditsMeta.current_page)
        || root.creditsPage
    readonly property bool creditsEmpty: !root.creditsLoading && root.creditsError.length === 0
        && root.credits.length === 0
    readonly property string creditsEmptyText: root.queryText.length > 0 ? "No matching credits."
        : "No available credits in this category."

    readonly property alias stateView: stateViewItem
    readonly property alias creditsStateView: creditsStateViewItem
    readonly property alias searchField: searchFieldItem
    readonly property alias kindTabsControl: kindTabsItem
    readonly property alias creditsRepeater: creditsRepeaterItem
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias portrait: portraitArt
    readonly property alias biographyText: biographyLabel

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

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function navigate(path, replace) {
        if (!root.router) return;
        if (replace === true && typeof root.router.replace === "function") root.router.replace(path);
        else if (typeof root.router.navigate === "function") root.router.navigate(path);
    }

    function kindKnown(kind) {
        for (let i = 0; i < root.kinds.length; ++i) {
            if (root.kinds[i].key === kind) return true;
        }
        return false;
    }

    function defaultKindFor(person) {
        if (!person) return "movie";
        for (let i = 0; i < root.kinds.length; ++i) {
            const entry = root.kinds[i];
            if (Number(person[entry.countField]) > 0) return entry.key;
        }
        return "movie";
    }

    function buildKindTabs() {
        const tabs = [];
        for (let i = 0; i < root.kinds.length; ++i) {
            const entry = root.kinds[i];
            const count = root.person ? Number(root.person[entry.countField]) || 0 : 0;
            tabs.push({ key: entry.key, label: entry.label + " (" + count + ")" });
        }
        return tabs;
    }

    function buildPath() {
        const parts = [];
        if (root.creditsKind.length > 0) parts.push("kind=" + root.encode(root.creditsKind));
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        if (root.creditsPage > 1) parts.push("page=" + root.creditsPage);
        return "/people/" + root.encode(root.personId) + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function load() {
        root.person = null;
        root.notFound = false;
        root.profileError = "";
        root.profileLoading = false;
        root.credits = [];
        root.creditsMeta = {};
        root.creditsError = "";
        root.creditsLoading = false;
        const requestedKind = root.queryParam("kind", "");
        root.creditsKind = root.kindKnown(requestedKind) ? requestedKind : "";
        root.queryText = root.queryParam("q", "");
        root.creditsPage = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        if (!root.api || typeof root.api.get !== "function" || root.personId.length === 0) {
            root.profileLoading = false;
            return;
        }
        root.profileLoading = true;
        root.api.get("/api/people/" + root.encode(root.personId), function(response) {
            root.profileLoading = false;
            if (!response || response.ok !== true) {
                if (response && response.status === 404) {
                    root.notFound = true;
                    root.person = null;
                    return;
                }
                root.profileError = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            if (!data || typeof data !== "object") {
                root.notFound = true;
                root.person = null;
                return;
            }
            root.person = data;
            if (root.creditsKind.length === 0) root.creditsKind = root.defaultKindFor(data);
            root.loadCredits(root.creditsPage);
        });
    }

    function reloadBoth() {
        const kind = root.creditsKind;
        root.load();
        if (root.kindKnown(kind)) root.creditsKind = kind;
    }

    function loadCredits(page) {
        if (root.creditsKind.length === 0) root.creditsKind = "movie";
        root.creditsPage = Math.max(1, Number(page) || 1);
        if (!root.api || typeof root.api.getWithQuery !== "function" || root.personId.length === 0) {
            root.creditsLoading = false;
            root.creditsError = "";
            return;
        }
        root.creditsLoading = true;
        root.creditsError = "";
        const query = { kind: root.creditsKind, page: root.creditsPage, limit: 50 };
        if (root.queryText.length > 0) query.q = root.queryText;
        const requestedKind = root.creditsKind;
        const requestedPage = root.creditsPage;
        root.api.getWithQuery("/api/people/" + root.encode(root.personId) + "/credits", query,
                              function(response) {
            if (root.creditsKind !== requestedKind || root.creditsPage !== requestedPage) return;
            root.creditsLoading = false;
            if (!response || response.ok !== true) {
                if (response && response.status === 404) {
                    root.notFound = true;
                    root.credits = [];
                    return;
                }
                root.creditsError = response && response.error ? String(response.error)
                    : "Unable to load results. Try again.";
                root.credits = [];
                return;
            }
            const body = response.data || {};
            root.credits = Array.isArray(body.data) ? body.data : [];
            root.creditsMeta = body.meta && typeof body.meta === "object" ? body.meta : {};
            root.creditsError = "";
        });
    }

    function selectKind(kind) {
        if (!root.kindKnown(kind) || kind === root.creditsKind) return;
        root.creditsKind = kind;
        root.creditsPage = 1;
        root.navigate(root.buildPath(), true);
        root.loadCredits(1);
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.creditsPage = 1;
        root.navigate(root.buildPath(), true);
        root.loadCredits(1);
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.currentPage && root.credits.length > 0) return;
        root.creditsPage = target;
        root.navigate(root.buildPath(), true);
        root.loadCredits(target);
    }

    function creditLabel(credit) {
        if (!credit) return "";
        const job = credit.job || credit.role || "";
        const character = credit.characterName ? " as " + String(credit.characterName) : "";
        const credited = credit.creditedName ? " (credited as " + String(credit.creditedName) + ")" : "";
        return String(job) + character + credited;
    }

    function workRolesText(work) {
        if (!work || !work.roles || work.roles.length === 0) return "";
        const labels = [];
        for (let i = 0; i < work.roles.length; ++i) labels.push(root.creditLabel(work.roles[i]));
        return labels.join(" · ");
    }

    function workPath(work) {
        if (!work) return "";
        const id = root.encode(work.publicId);
        switch (String(work.kind || "")) {
        case "movie": return "/movies/" + id;
        case "series": return "/tv/series/" + id;
        case "episode": return "/tv/episodes/" + id;
        case "album": return "/music/albums/" + id;
        case "song": return "/music/songs/" + id;
        default: return "";
        }
    }

    function openWork(work) {
        const path = root.workPath(work);
        if (path.length > 0) root.navigate(path);
    }

    function buildFacts() {
        const list = [];
        const person = root.person;
        if (!person) return list;
        if (person.birthDate) list.push({ label: "Born", value: String(person.birthDate) });
        if (person.deathDate) list.push({ label: "Died", value: String(person.deathDate) });
        else if (person.isDeceased) list.push({ label: "Died", value: "Date unknown" });
        if (person.age !== undefined && person.age !== null) {
            list.push({ label: person.isDeceased ? "Age at death" : "Age", value: String(person.age) });
        }
        if (person.birthplace) list.push({ label: "Birthplace", value: String(person.birthplace) });
        if (person.sex) list.push({ label: "Sex", value: String(person.sex) });
        if (person.gender) list.push({ label: "Gender", value: String(person.gender) });
        if (person.aliases && person.aliases.length > 0) {
            list.push({ label: "Also known as", value: person.aliases.join(", ") });
        }
        return list;
    }

    Component.onCompleted: root.load()

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.profileLoading && !root.creditsLoading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            DesktopButton {
                objectName: "personBackButton"
                text: "Back to People"
                iconName: "chevron-left"
                variant: "link"
                size: "sm"
                onClicked: root.navigate("/people")
            }

            Row {
                width: parent.width
                spacing: 12

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.displayTitle
                    typeRole: DesktopTheme.text.hero
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.profileLoading
                errorMessage: root.profileError
                empty: root.profileEmpty
                emptyTitle: "Person not found"
                emptyDescription: root.notFound ? "This person is unavailable." : "Could not load this person."
                loadingText: "Loading person…"
                onRetryRequested: root.reloadBoth()
            }

            Column {
                width: parent.width
                spacing: 18
                visible: root.person !== null && !root.profileLoading && root.profileError.length === 0

                Row {
                    width: parent.width
                    spacing: 20

                    Rectangle {
                        width: 160
                        height: 240
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.muted
                        clip: true

                        DesktopArtwork {
                            id: portraitArt
                            anchors.fill: parent
                            source: root.person && root.person.profileUrl
                                ? String(root.person.profileUrl) : ""
                            iconName: "artists"
                            iconSize: 36
                        }
                    }

                    Column {
                        width: Math.max(0, parent.width - 180)
                        spacing: 12

                        DesktopText {
                            id: biographyLabel
                            width: parent.width
                            visible: text.length > 0
                            text: root.person && root.person.biography
                                ? String(root.person.biography) : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.cardForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Flow {
                            width: parent.width
                            spacing: 20

                            Repeater {
                                model: root.facts
                                delegate: Column {
                                    width: 220
                                    spacing: 2

                                    DesktopText {
                                        text: modelData.label
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                    }

                                    DesktopText {
                                        width: 220
                                        text: modelData.value
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WordWrap
                                        elide: Text.ElideNone
                                    }
                                }
                            }
                        }
                    }
                }

                Row {
                    width: parent.width
                    spacing: 10

                    DesktopTextField {
                        id: searchFieldItem
                        objectName: "personCreditsSearch"
                        width: Math.min(320, parent.width - searchButtonItem.width - parent.spacing)
                        label: "Search this person’s credits"
                        placeholderText: "Title"
                        onAccepted: root.applySearch()
                    }

                    DesktopButton {
                        id: searchButtonItem
                        objectName: "personCreditsSearchButton"
                        anchors.bottom: parent.bottom
                        text: "Search"
                        iconName: "search"
                        variant: "secondary"
                        size: "sm"
                        onClicked: root.applySearch()
                    }
                }

                DesktopTabs {
                    id: kindTabsItem
                    objectName: "personKindTabs"
                    width: parent.width
                    model: root.kindTabs
                    currentKey: root.creditsKind
                    onTabSelected: function(key) { root.selectKind(key); }
                }

                MediaStateView {
                    id: creditsStateViewItem
                    width: parent.width
                    loading: root.creditsLoading
                    errorMessage: root.creditsError
                    empty: root.creditsEmpty
                    emptyTitle: "Credits"
                    emptyDescription: root.creditsEmptyText
                    loadingText: "Loading credits…"
                    onRetryRequested: root.loadCredits(root.creditsPage)
                }

                Column {
                    width: parent.width
                    spacing: 4
                    visible: !root.creditsLoading && root.creditsError.length === 0
                        && root.credits.length > 0

                    Repeater {
                        id: creditsRepeaterItem
                        model: root.credits
                        delegate: Rectangle {
                            width: parent.width
                            height: 64
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                x: 14
                                anchors.verticalCenter: parent.verticalCenter
                                width: parent.width - 28
                                spacing: 3

                                DesktopButton {
                                    /** Names the credit to `DesktopPageScrollArea`. */
                                    property string positionKey: String(modelData.publicId)
                                    text: modelData && modelData.title
                                        ? String(modelData.title) : "Untitled"
                                    variant: "link"
                                    size: "sm"
                                    alignment: Text.AlignLeft
                                    onClicked: root.openWork(modelData)
                                }

                                DesktopText {
                                    width: parent.width
                                    text: root.workRolesText(modelData)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }
                }

                Row {
                    width: parent.width
                    spacing: 10
                    visible: root.totalPages > 1 && !root.creditsLoading

                    DesktopButton {
                        id: previousButtonItem
                        text: "Previous"
                        variant: "ghost"
                        size: "sm"
                        enabled: root.currentPage > 1
                        onClicked: root.setPage(root.currentPage - 1)
                    }

                    DesktopText {
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.currentPage + " / " + root.totalPages
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopButton {
                        id: nextButtonItem
                        text: "Next"
                        variant: "ghost"
                        size: "sm"
                        enabled: root.currentPage < root.totalPages
                        onClicked: root.setPage(root.currentPage + 1)
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
