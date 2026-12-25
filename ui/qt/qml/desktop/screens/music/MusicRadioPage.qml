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
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string routeName: "music.radio"

    property string activeTab: "countries"
    readonly property var tabs: [
        { key: "countries", label: "Countries", icon: "globe" },
        { key: "stations", label: "Stations", icon: "radio" },
        { key: "starred", label: "Starred", icon: "star" }
    ]
    /** The stations of a tab are read once it is opened, and stay after that. */
    property bool stationsOpened: false
    property bool starredOpened: false

    property string countryFilter: ""
    property string stationQuery: ""
    property string stationCountry: ""
    /** The country whose stations are being updated. */
    property string updatingCountry: ""

    readonly property var visibleCountries: {
        const wanted = root.countryFilter.trim().toLowerCase();
        return countriesRead.rows.filter(country => [country.name, country.code].some(text => String(text || "").toLowerCase().includes(wanted)));
    }
    /** `subscribed`, `awaited`, `subscriptionsKnown` and `subscriptionsFailure`. */
    readonly property var subscriptions: countriesRead.value || ({ subscribed: [], awaited: [], subscriptionsKnown: false, subscriptionsFailure: "" })
    readonly property var subscribedCodes: root.subscriptions.subscribed
    readonly property var starredIds: starredRead.rows.map(row => row.stationId)
    readonly property alias subscribing: subscriptionActions.busy

    readonly property alias tabStrip: tabStrip
    readonly property alias countriesRead: countriesRead
    readonly property alias starredRead: starredRead
    readonly property alias stations: stations
    readonly property alias starredStations: starredStations
    readonly property alias countriesRepeater: countryGrid.cards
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

    function focusInitial() { root.forceActiveFocus(); }

    function selectTab(tab) {
        root.activeTab = tab;
        if (tab === "stations") root.stationsOpened = true;
        if (tab === "starred") root.starredOpened = true;
    }

    function refresh() {
        for (const read of [countriesRead, starredRead, stations, starredStations]) read.refresh();
    }

    function toggleSubscription(country) {
        if (subscriptionActions.busy) return;
        subscriptionActions.call(country.subscribed ? "radio.unsubscribe" : "radio.subscribe",
            { countryCode: country.code, sourceId: country.sourceId }, answer => {
            if (!answer.ok) DesktopToasts.error(answer.error);
        });
    }

    function updateStations(country) {
        if (root.updatingCountry.length > 0) return;
        root.updatingCountry = country.code;
        updateActions.call("radio.updateStations", { countryCode: country.code, name: country.name }, answer => {
            root.updatingCountry = "";
            if (answer.ok) DesktopToasts.success(answer.value.message);
            else DesktopToasts.error(answer.error);
        });
    }

    function toggleStar(stationId) {
        if (starActions.busy) return;
        starActions.call(root.starredIds.includes(stationId) ? "radio.unstar" : "radio.star", { stationId: stationId }, answer => {
            if (!answer.ok) DesktopToasts.error(answer.error);
        });
    }

    function applyStationFilter() {
        stationDebounce.stop();
        const filter = root.stationCountry.length > 0 ? { country: root.stationCountry } : {};
        const query = root.stationQuery.trim();
        stations.parameters = query.length > 0 ? Object.assign({ q: query }, filter) : filter;
    }

    onStationQueryChanged: stationDebounce.restart()
    onStationCountryChanged: root.applyStationFilter()

    ClientRead {
        id: countriesRead
        client: root.client
        name: "radio.countries"
    }

    ClientRead {
        id: starredRead
        client: root.client
        name: "radio.starred"
    }

    ClientRead {
        id: stations
        client: root.client
        name: "radio.stations"
        active: root.stationsOpened
    }

    ClientRead {
        id: starredStations
        client: root.client
        name: "radio.starredStations"
        active: root.starredOpened
    }

    ClientActions { id: subscriptionActions; client: root.client }
    ClientActions { id: updateActions; client: root.client }
    ClientActions { id: starActions; client: root.client }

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

        DesktopPageHeader {
            width: parent.width
            title: "Radio"
            subtitle: "Browse internet radio stations from around the world."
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
            visible: root.subscriptions.subscriptionsFailure.length > 0 && root.activeTab !== "starred"
            width: parent.width
            spacing: 12

            DesktopText {
                width: Math.min(implicitWidth, parent.width - subscriptionsRetry.width - parent.spacing)
                anchors.verticalCenter: parent.verticalCenter
                text: "Your subscribed countries are missing: " + root.subscriptions.subscriptionsFailure
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
            }

            DesktopButton {
                id: subscriptionsRetry
                objectName: "radioSubscriptionsRetry"
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: countriesRead.retry()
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
        // The lists reach the edge of the page and end with this much room.
        anchors.bottomMargin: 0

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
                visible: countriesRead.loading
                running: visible
            }

            DesktopErrorState {
                id: countriesErrorState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: countriesRead.errorMessage.length > 0
                title: "Could not load radio countries"
                message: countriesRead.errorMessage
                onRetryRequested: countriesRead.retry()
            }

            DesktopEmptyState {
                id: countriesEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !countriesScroll.visible && !countriesRead.loading
                    && countriesRead.errorMessage.length === 0
                title: root.countryFilter.length > 0 ? "No countries match your filter." : "No countries available."
            }

            DesktopScrollArea {
                id: countriesScroll
                anchors.fill: parent
                anchors.topMargin: countryFilterInput.height + 16
                bottomPadding: 24
                visible: !countriesRead.loading && root.visibleCountries.length > 0

                DesktopCardGrid {
                    id: countryGrid
                    width: parent.width
                    view: countriesScroll.flickableItem
                    cellWidth: DesktopTheme.scaled(280)
                    cellHeight: DesktopTheme.scaled(112)
                    spacing: 12
                    items: root.visibleCountries
                    keyField: "code"

                    ArrowGroup { page: countriesScroll.flickableItem }

                    delegate: FocusScope {
                        id: countryCard
                        readonly property var country: JSON.parse(model.json)
                        readonly property string code: country.code
                        readonly property bool subscribed: country.subscribed

                        Rectangle {
                            anchors.fill: parent
                            radius: DesktopTheme.radius.lg
                            color: DesktopTheme.color.card
                            border.width: 1
                            border.color: countryCard.subscribed ? DesktopTheme.color.primary : DesktopTheme.color.border
                        }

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
                                text: countryCard.country.stationsText
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            Row {
                                spacing: 6

                                DesktopButton {
                                    objectName: "radioCountrySubscribe-" + countryCard.code
                                    text: countryCard.subscribed ? "Unsubscribe" : "Subscribe"
                                    Accessible.name: text + ": " + countryCard.country.name
                                    size: "sm"
                                    variant: countryCard.subscribed ? "secondary" : "primary"
                                    // Without the subscriptions it is not known which of the two applies.
                                    enabled: !root.subscribing && root.subscriptions.subscriptionsKnown
                                    onClicked: root.toggleSubscription(countryCard.country)
                                }

                                DesktopButton {
                                    objectName: "radioCountryRefresh-" + countryCard.code
                                    text: root.updatingCountry === countryCard.code ? "Updating…" : "Update stations"
                                    Accessible.name: text + ": " + countryCard.country.name
                                    size: "sm"
                                    variant: "ghost"
                                    visible: countryCard.subscribed
                                    enabled: root.updatingCountry.length === 0
                                    onClicked: root.updateStations(countryCard.country)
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

                    ArrowGroup {}

                    Repeater {
                        model: [""].concat(root.subscribedCodes)

                        delegate: DesktopButton {
                            objectName: "radioStationCountry-" + modelData
                            text: modelData.length > 0 ? modelData : "All"
                            size: "sm"
                            variant: "ghost"
                            twoState: true
                            checked: root.stationCountry === modelData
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
                onRetryRequested: stations.retry()
            }

            DesktopEmptyState {
                id: stationsEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !stations.loading && stations.errorMessage.length === 0 && stations.rows.length === 0
                title: root.subscriptions.awaited.includes(root.stationCountry)
                    ? "The server has not fetched this country's stations yet." : "No stations found."
            }

            RadioStationList {
                id: stationsList
                objectName: "radioStationsList"
                anchors.fill: parent
                anchors.topMargin: stationFilters.height + 16
                visible: !stations.loading && stations.errorMessage.length === 0
                source: stations
                starredIds: root.starredIds
                onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
            }
        }

        Item {
            anchors.fill: parent
            visible: root.activeTab === "starred"

            DesktopSpinner {
                anchors.centerIn: parent
                visible: starredStations.loading
                running: visible
            }

            DesktopErrorState {
                id: starredErrorState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: starredStations.errorMessage.length > 0
                title: "Could not load starred stations"
                message: starredStations.errorMessage
                onRetryRequested: starredStations.retry()
            }

            DesktopEmptyState {
                id: starredEmptyState
                anchors.centerIn: parent
                width: Math.min(420, parent.width)
                visible: !starredStations.loading && !starredErrorState.visible
                    && starredStations.rows.length === 0
                title: "No starred stations yet."
                description: "Star stations while browsing to see them here."
            }

            RadioStationList {
                id: starredList
                objectName: "radioStarredList"
                anchors.fill: parent
                visible: !starredStations.loading && !starredErrorState.visible
                source: starredStations
                starredIds: root.starredIds
                onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
            }
        }
    }
}
