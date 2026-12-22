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
    property bool selfNavigating: false
    property string title: root.displayTitle

    readonly property alias person: personRead.value
    readonly property alias profileLoading: personRead.loading
    readonly property bool notFound: personRead.notFound || creditsRead.notFound
    readonly property string profileError: root.notFound ? "" : personRead.errorMessage
    readonly property alias credits: creditsRead.rows
    readonly property alias creditsLoading: creditsRead.loading
    readonly property alias creditsError: creditsRead.errorMessage
    property alias creditsPage: creditsRead.page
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
    // As text, the tabs change only when a label does, which keeps the keyboard focus in them.
    readonly property string kindTabsJson: JSON.stringify(root.buildKindTabs())
    readonly property var kindTabs: JSON.parse(root.kindTabsJson)
    readonly property var facts: root.buildFacts()
    readonly property bool profileEmpty: !root.profileLoading && root.profileError.length === 0
        && (root.notFound || root.person === null)
    readonly property alias totalPages: creditsRead.lastPage
    readonly property alias currentPage: creditsRead.currentPage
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

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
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
        const kind = root.queryParam("kind", "");
        root.creditsKind = root.kindKnown(kind) ? kind : root.person ? root.defaultKindFor(root.person) : "";
        root.queryText = root.queryParam("q", "");
        root.creditsPage = Math.max(1, Number(root.queryParam("page", "1")) || 1);
        if (root.searchField) root.searchField.text = root.queryText;
        root.reloadBoth();
    }

    function reloadBoth() {
        personRead.load();
        creditsRead.load();
    }

    function selectKind(kind) {
        if (!root.kindKnown(kind) || kind === root.creditsKind) return;
        root.creditsKind = kind;
        root.creditsPage = 1;
        root.navigate(root.buildPath());
        creditsRead.load();
    }

    function applySearch() {
        root.queryText = root.searchField.text.trim();
        root.creditsPage = 1;
        root.navigate(root.buildPath());
        creditsRead.load();
    }

    function setPage(nextPage) {
        const target = Math.max(1, Math.min(root.totalPages, Number(nextPage) || 1));
        if (target === root.currentPage && root.credits.length > 0) return;
        root.creditsPage = target;
        root.navigate(root.buildPath());
        creditsRead.load();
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

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { if (root.selfNavigating) return; root.load(); }
    }

    DesktopLiveRead {
        id: personRead
        api: root.api
        path: root.personId.length > 0 ? "/api/people/" + root.encode(root.personId) : ""
        failure: "Unable to load results. Try again."
        families: ["catalog"]
        sampleInterval: 30000
        onChanged: {
            if (!root.person || root.creditsKind.length > 0) return;
            root.creditsKind = root.defaultKindFor(root.person);
            creditsRead.load();
        }
    }

    DesktopLiveRead {
        id: creditsRead
        api: root.api
        path: root.creditsKind.length > 0 ? personRead.path + "/credits" : ""
        query: ({ kind: root.creditsKind, q: root.queryText })
        limit: 50
        failure: "Unable to load results. Try again."
        families: ["catalog"]
        sampleInterval: 30000
    }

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

            DesktopBackLink {
                readonly property bool fromDirectors: openedFrom("/movies/directors") >= 0
                objectName: "personBackButton"
                text: fromDirectors ? "Back to Directors" : "Back to People"
                router: root.router
                path: fromDirectors ? "/movies/directors" : "/people"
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
                                model: DesktopRowModel { items: root.facts; keyField: "label" }
                                delegate: Column {
                                    readonly property var fact: JSON.parse(model.json)
                                    width: 220
                                    spacing: 2

                                    DesktopText {
                                        text: fact.label
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                    }

                                    DesktopText {
                                        width: 220
                                        text: fact.value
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
                    onRetryRequested: creditsRead.load()
                }

                Column {
                    width: parent.width
                    spacing: 4
                    visible: !root.creditsLoading && root.creditsError.length === 0
                        && root.credits.length > 0

                    Repeater {
                        id: creditsRepeaterItem
                        model: DesktopRowModel { items: root.credits }
                        delegate: Rectangle {
                            id: workRow
                            readonly property var work: JSON.parse(model.json)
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

                                DesktopTextLink {
                                    /** Names the credit to `DesktopPageScrollArea`. */
                                    property string positionKey: String(workRow.work.publicId)
                                    objectName: "personCreditTitle"
                                    width: Math.min(implicitWidth, parent.width)
                                    text: workRow.work.title ? String(workRow.work.title) : "Untitled"
                                    onClicked: root.openWork(workRow.work)
                                }

                                DesktopText {
                                    width: parent.width
                                    text: root.workRolesText(workRow.work)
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
