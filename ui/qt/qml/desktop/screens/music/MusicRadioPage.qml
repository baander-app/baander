import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Internet radio: country subscriptions, the stations of a country or a search, and the starred stations.
 * The station that plays belongs to `DesktopRadio`, so it goes on when the page closes.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property string routeName: "music.radio"

    property string activeTab: "countries"
    readonly property var tabs: [
        { key: "countries", label: "Countries", icon: "globe" },
        { key: "stations", label: "Stations", icon: "radio" },
        { key: "starred", label: "Starred", icon: "star" }
    ]
    /** The starred stations are read once their tab is opened, and stay after that. */
    property bool starredOpened: false

    property string countryFilter: ""
    property string stationQuery: ""
    property string stationCountry: ""

    property string pendingCountry: ""
    property string refreshingCountry: ""
    property string pendingStation: ""

    readonly property var visibleCountries: root.sortedCountries(countriesRead.rows, root.countryFilter)
    readonly property var subscribedCodes: subscriptionsRead.rows
        .map(subscription => String(subscription.countryCode || "").toUpperCase())
        .filter((code, index, codes) => code.length > 0 && codes.indexOf(code) === index)

    readonly property alias tabStrip: tabStrip
    readonly property alias countriesRead: countriesRead
    readonly property alias subscriptionsRead: subscriptionsRead
    readonly property alias starredRead: starredRead
    readonly property alias stations: stations
    readonly property alias starredStations: starredStations
    readonly property alias countriesRepeater: countriesRepeater
    readonly property alias stationsList: stationsList
    readonly property alias starredList: starredList
    readonly property alias countriesErrorState: countriesErrorState
    readonly property alias countriesEmptyState: countriesEmptyState
    readonly property alias stationsErrorState: stationsErrorState
    readonly property alias stationsEmptyState: stationsEmptyState
    readonly property alias starredErrorState: starredErrorState
    readonly property alias starredEmptyState: starredEmptyState
    readonly property alias subscriptionsNotice: subscriptionsNotice

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    function focusInitial() { root.forceActiveFocus(); }

    function selectTab(tab) {
        root.activeTab = tab;
        if (tab === "stations" && stations.filter === null) root.applyStationFilter();
        if (tab === "starred") root.starredOpened = true;
    }

    function load() {
        countriesRead.load();
        subscriptionsRead.load();
        starredRead.load();
    }

    function refresh() {
        countriesRead.refresh();
        subscriptionsRead.refresh();
        starredRead.refresh();
        if (stations.filter !== null) stations.fetch(null);
        if (root.starredOpened) starredStations.fetch(null);
    }

    /** Subscribed countries first, then those with the most stations. */
    function sortedCountries(countries, filter) {
        const wanted = filter.trim().toLowerCase();
        return countries
            .filter(country => String(country.name || "").toLowerCase().includes(wanted)
                || String(country.code || "").toLowerCase().includes(wanted))
            .sort((a, b) => Number(root.isSubscribed(b.code)) - Number(root.isSubscribed(a.code))
                || Number(b.station_count || 0) - Number(a.station_count || 0)
                || String(a.name || "").localeCompare(String(b.name || "")));
    }

    function subscriptionFor(code) {
        const wanted = String(code || "").toUpperCase();
        return subscriptionsRead.rows.find(row => String(row.countryCode || "").toUpperCase() === wanted) || null;
    }

    function isSubscribed(code) { return root.subscriptionFor(code) !== null; }

    function toggleSubscription(country) {
        if (root.pendingCountry.length > 0) return;
        const code = String(country.code).toUpperCase();
        const subscription = root.subscriptionFor(code);
        root.pendingCountry = code;
        const finish = function(response) {
            root.pendingCountry = "";
            if (!helper.ok(response)) {
                DesktopToasts.failure(response, "The subscription could not be changed.");
                return;
            }
            subscriptionsRead.refresh();
        };
        const path = "/api/radio/subscriptions";
        if (subscription) {
            helper.invoke("DELETE", path + "/" + encodeURIComponent(code), { sourceId: subscription.sourceId }, {}, finish);
        } else {
            helper.post(path, { countryCode: code }, finish);
        }
    }

    function refreshCountry(country) {
        if (root.refreshingCountry.length > 0) return;
        const code = String(country.code).toUpperCase();
        root.refreshingCountry = code;
        helper.post("/api/radio/subscriptions/" + encodeURIComponent(code) + "/refresh", {}, function(response) {
            root.refreshingCountry = "";
            if (helper.ok(response)) DesktopToasts.success("The stations of " + country.name + " are being updated.");
            else DesktopToasts.failure(response, "The stations could not be updated.");
        });
    }

    function isStarred(stationId) {
        return starredRead.rows.some(row => row.stationId === stationId);
    }

    function toggleStar(stationId) {
        if (root.pendingStation.length > 0) return;
        const starred = root.isStarred(stationId);
        root.pendingStation = stationId;
        const finish = function(response) {
            root.pendingStation = "";
            if (!helper.ok(response)) {
                DesktopToasts.failure(response, "The starred stations could not be changed.");
                return;
            }
            const others = starredRead.rows.filter(row => row.stationId !== stationId);
            starredRead.show(starred ? others : others.concat([{ stationId: stationId }]), starredRead.meta);
        };
        if (starred) helper.remove("/api/radio/starred/" + encodeURIComponent(stationId), finish);
        else helper.post("/api/radio/starred", { stationId: stationId }, finish);
    }

    function applyStationFilter() {
        stationDebounce.stop();
        const filter = {};
        if (root.stationCountry.length > 0) filter.country = root.stationCountry;
        if (root.stationQuery.trim().length > 0) filter.q = root.stationQuery.trim();
        if (JSON.stringify(filter) !== JSON.stringify(stations.filter)) stations.filter = filter;
    }

    onStationQueryChanged: stationDebounce.restart()
    onStationCountryChanged: root.applyStationFilter()
    Component.onCompleted: root.load()

    MusicApi {
        id: helper
        api: root.api
    }

    DesktopLiveRead {
        id: countriesRead
        api: root.api
        path: "/api/radio/countries"
        families: ["radio"]
        failure: "The countries could not be loaded."
    }

    DesktopLiveRead {
        id: subscriptionsRead
        api: root.api
        path: "/api/radio/subscriptions"
        families: ["radio"]
        held: root.pendingCountry.length > 0
        failure: "Your subscriptions could not be loaded."
    }

    DesktopLiveRead {
        id: starredRead
        api: root.api
        path: "/api/radio/starred"
        families: ["radio"]
        held: root.pendingStation.length > 0
        failure: "Your starred stations could not be loaded."
    }

    RadioStations {
        id: stations
        api: root.api
    }

    RadioStations {
        id: starredStations
        api: root.api
        ids: root.starredOpened && starredRead.value !== null ? starredRead.rows.map(row => String(row.stationId)) : null
    }

    Timer {
        id: stationDebounce
        interval: 300
        onTriggered: root.applyStationFilter()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        id: top
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 24
        spacing: 16

        ExtrasPageHeader {
            width: parent.width
            title: "Radio"
            subtitle: "Browse internet radio stations from around the world."
            iconName: "radio"
        }

        Item {
            width: parent.width
            height: tabStrip.implicitHeight

            DesktopTabs {
                id: tabStrip
                objectName: "radioTabs"
                anchors.left: parent.left
                anchors.right: refreshButton.left
                anchors.rightMargin: 8
                model: root.tabs
                currentKey: root.activeTab
                onTabSelected: function(key) { root.selectTab(key); }
            }

            DesktopButton {
                id: refreshButton
                objectName: "radioRefresh"
                anchors.right: parent.right
                anchors.verticalCenter: parent.verticalCenter
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                onClicked: root.refresh()
            }
        }

        Row {
            id: subscriptionsNotice
            objectName: "radioSubscriptionsError"
            visible: subscriptionsRead.errorMessage.length > 0 && root.activeTab !== "starred"
            width: parent.width
            spacing: 12

            DesktopText {
                width: Math.min(implicitWidth, parent.width - subscriptionsRetry.width - parent.spacing)
                anchors.verticalCenter: parent.verticalCenter
                text: "Your subscribed countries are missing: " + subscriptionsRead.errorMessage
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
            }

            DesktopButton {
                id: subscriptionsRetry
                objectName: "radioSubscriptionsRetry"
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: subscriptionsRead.load()
            }
        }
    }

    Item {
        id: body
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: top.bottom
        anchors.bottom: parent.bottom
        anchors.margins: 24
        anchors.topMargin: 16

        Item {
            anchors.fill: parent
            visible: root.activeTab === "countries"

            DesktopTextField {
                id: countryFilterInput
                objectName: "radioCountryFilter"
                width: Math.min(320, parent.width)
                placeholderText: "Filter countries..."
                text: root.countryFilter
                onTextChanged: root.countryFilter = text
            }

            DesktopSpinner {
                anchors.centerIn: parent
                visible: countriesRead.loading || subscriptionsRead.loading
                running: visible
            }

            DesktopErrorState {
                id: countriesErrorState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: countriesRead.errorMessage.length > 0
                title: "Could not load radio countries"
                message: countriesRead.errorMessage
                onRetryRequested: countriesRead.load()
            }

            DesktopEmptyState {
                id: countriesEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !countriesScroll.visible && !countriesRead.loading && !subscriptionsRead.loading
                    && countriesRead.errorMessage.length === 0
                title: root.countryFilter.length > 0 ? "No countries match your filter." : "No countries available."
            }

            DesktopScrollArea {
                id: countriesScroll
                anchors.fill: parent
                anchors.topMargin: countryFilterInput.height + 16
                visible: !countriesRead.loading && !subscriptionsRead.loading && root.visibleCountries.length > 0

                Flow {
                    objectName: "radioCountriesList"
                    width: parent.width
                    spacing: 12

                    Repeater {
                        id: countriesRepeater
                        model: DesktopRowModel { items: root.visibleCountries; keyField: "code" }

                        delegate: Rectangle {
                            id: countryCard
                            readonly property var country: JSON.parse(model.json)
                            readonly property string code: String(country.code || "").toUpperCase()
                            readonly property bool subscribed: root.isSubscribed(code)
                            width: 280
                            height: 112
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: subscribed ? DesktopTheme.color.primary : DesktopTheme.color.border

                            Column {
                                anchors.fill: parent
                                anchors.margins: 12
                                spacing: 6

                                Row {
                                    width: parent.width
                                    spacing: 8

                                    DesktopIcon {
                                        anchors.verticalCenter: parent.verticalCenter
                                        name: countryCard.subscribed ? "check" : "globe"
                                        size: 16
                                        color: countryCard.subscribed ? DesktopTheme.color.accentText
                                            : DesktopTheme.color.mutedForeground
                                    }

                                    DesktopText {
                                        width: Math.max(0, parent.width - 24)
                                        text: countryCard.country.name + " (" + countryCard.code + ")"
                                        typeRole: DesktopTheme.text.bodySm
                                        fontWeight: 500
                                        color: DesktopTheme.color.foreground
                                    }
                                }

                                DesktopText {
                                    width: parent.width
                                    readonly property int count: Number(countryCard.country.station_count || 0)
                                    text: count + (count === 1 ? " station" : " stations")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }

                                Row {
                                    spacing: 6

                                    DesktopButton {
                                        objectName: "radioCountrySubscribe-" + countryCard.code
                                        text: countryCard.subscribed ? "Unsubscribe" : "Subscribe"
                                        size: "sm"
                                        variant: countryCard.subscribed ? "secondary" : "primary"
                                        // Without the subscriptions it is not known which of the two applies.
                                        enabled: root.pendingCountry.length === 0 && subscriptionsRead.value !== null
                                        onClicked: root.toggleSubscription(countryCard.country)
                                    }

                                    DesktopButton {
                                        objectName: "radioCountryRefresh-" + countryCard.code
                                        text: root.refreshingCountry === countryCard.code ? "Updating…" : "Update stations"
                                        size: "sm"
                                        variant: "ghost"
                                        visible: countryCard.subscribed
                                        enabled: root.refreshingCountry.length === 0
                                        onClicked: root.refreshCountry(countryCard.country)
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        Item {
            anchors.fill: parent
            visible: root.activeTab === "stations"

            Row {
                id: stationFilters
                width: parent.width
                spacing: 12

                DesktopTextField {
                    id: stationSearchInput
                    objectName: "radioStationSearch"
                    width: Math.min(320, parent.width * 0.45)
                    placeholderText: "Search stations..."
                    text: root.stationQuery
                    onTextChanged: root.stationQuery = text
                    onAccepted: root.applyStationFilter()
                }

                Flow {
                    width: Math.max(0, parent.width - stationSearchInput.width - 12)
                    spacing: 6

                    Repeater {
                        model: [""].concat(root.subscribedCodes)

                        delegate: DesktopButton {
                            objectName: "radioStationCountry-" + modelData
                            text: modelData.length > 0 ? modelData : "All"
                            size: "sm"
                            variant: root.stationCountry === modelData ? "secondary" : "ghost"
                            onClicked: root.stationCountry = modelData
                        }
                    }
                }
            }

            DesktopSpinner {
                anchors.centerIn: parent
                visible: stations.loading
                running: visible
            }

            DesktopErrorState {
                id: stationsErrorState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: stations.errorMessage.length > 0
                title: "Could not load radio stations"
                message: stations.errorMessage
                onRetryRequested: stations.load()
            }

            DesktopEmptyState {
                id: stationsEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !stations.loading && stations.errorMessage.length === 0 && stations.rows.length === 0
                title: "No stations found."
            }

            RadioStationList {
                id: stationsList
                objectName: "radioStationsList"
                anchors.fill: parent
                anchors.topMargin: stationFilters.height + 16
                visible: !stations.loading && stations.errorMessage.length === 0
                source: stations
                starredIds: starredRead.rows.map(row => row.stationId)
                onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
            }
        }

        Item {
            anchors.fill: parent
            visible: root.activeTab === "starred"

            DesktopSpinner {
                anchors.centerIn: parent
                visible: starredRead.loading || starredStations.loading
                running: visible
            }

            DesktopErrorState {
                id: starredErrorState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: starredRead.errorMessage.length > 0 || starredStations.errorMessage.length > 0
                title: "Could not load starred stations"
                message: starredRead.errorMessage || starredStations.errorMessage
                onRetryRequested: {
                    if (starredRead.errorMessage.length > 0) starredRead.load();
                    else starredStations.load();
                }
            }

            DesktopEmptyState {
                id: starredEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !starredRead.loading && !starredStations.loading && !starredErrorState.visible
                    && starredStations.rows.length === 0
                title: "No starred stations yet."
                description: "Star stations while browsing to see them here."
            }

            RadioStationList {
                id: starredList
                objectName: "radioStarredList"
                anchors.fill: parent
                visible: !starredRead.loading && !starredStations.loading && !starredErrorState.visible
                source: starredStations
                starredIds: starredRead.rows.map(row => row.stationId)
                onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
            }
        }
    }
}
