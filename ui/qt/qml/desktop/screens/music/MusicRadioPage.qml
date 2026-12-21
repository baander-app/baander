import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Web-parity radio page: country subscriptions and refresh, station search/filter, starred
 * stations and playback through the shared MusicEngine plus the radio session API.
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
        { key: "countries", label: "Countries", icon: "browse" },
        { key: "stations", label: "Stations", icon: "radio" },
        { key: "starred", label: "Starred", icon: "star" }
    ]

    property var countries: []
    property var subscriptions: []
    property var starred: []
    property var stations: []
    property var starredStations: []
    property string countryFilter: ""
    property string stationQuery: ""
    property string stationCountry: ""

    property string countriesState: "idle"
    property string countriesError: ""
    property string subscriptionsState: "idle"
    property string subscriptionsError: ""
    property string stationsState: "idle"
    property string stationsError: ""
    property string starredState: "idle"
    property string starredError: ""
    property string starredStationsState: "idle"
    property string starredStationsError: ""

    property string pendingCountryAction: ""
    property string refreshingCountry: ""
    property string pendingStationId: ""
    property string actionError: ""
    property string notice: ""

    property var activeStation: null
    property string activeStreamUrl: ""
    property bool playing: false
    property bool allStreamsFailed: false
    property int streamFallbackIndex: 0
    property var sortedActiveStreams: []
    property string streamError: ""
    property string sessionError: ""

    property int countriesGeneration: 0
    property int subscriptionsGeneration: 0
    property int stationsGeneration: 0
    property int starredGeneration: 0
    property int starredStationsGeneration: 0
    property int playGeneration: 0

    readonly property string state: root.countriesState
    readonly property string errorMessage: root.countriesError
    readonly property var visibleCountries: root.computeVisibleCountries()
    readonly property var stationCountryOptions: root.computeCountryOptions()

    readonly property alias header: header
    readonly property alias tabStrip: tabStrip
    readonly property alias countryFilterInput: countryFilterInput
    readonly property alias stationSearchInput: stationSearchInput
    readonly property alias countriesRepeater: countriesRepeater
    readonly property alias stationRepeater: stationRepeater
    readonly property alias starredRepeater: starredRepeater
    readonly property alias countriesErrorState: countriesErrorState
    readonly property alias stationsErrorState: stationsErrorState
    readonly property alias starredErrorState: starredErrorState
    readonly property alias countriesEmptyState: countriesEmptyState
    readonly property alias stationsEmptyState: stationsEmptyState
    readonly property alias starredEmptyState: starredEmptyState
    readonly property alias activeStationCard: activeStationCard
    readonly property alias stopButton: stopButton

    function focusInitial() { root.forceActiveFocus(); }

    function responseError(response) {
        if (!response) return "The request failed.";
        if (response.error && String(response.error).length > 0) return String(response.error);
        if (response.errorReason && String(response.errorReason).length > 0) return String(response.errorReason);
        if (response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function arrayPayload(response) {
        if (!response || response.ok !== true) return [];
        const payload = response.data;
        if (Array.isArray(payload)) return payload;
        if (payload && Array.isArray(payload.data)) return payload.data;
        return [];
    }

    function clearNotice() { root.notice = ""; }

    function selectTab(tab) {
        root.activeTab = tab;
        if (tab === "stations" && root.stationsState === "idle") root.loadStations();
        if (tab === "starred") root.loadStarredStations();
    }

    function loadCountries() {
        if (!root.api) {
            root.countriesState = "error";
            root.countriesError = "The desktop API bridge is not connected.";
            return;
        }
        root.countriesGeneration += 1;
        const generation = root.countriesGeneration;
        root.countriesState = "loading";
        root.countriesError = "";
        root.api.get("/api/radio/countries", function(response) {
            if (generation !== root.countriesGeneration) return;
            if (!response || response.ok !== true) {
                root.countriesState = "error";
                root.countriesError = root.responseError(response);
                return;
            }
            root.countries = root.arrayPayload(response);
            root.countriesState = "ready";
        });
    }

    function loadSubscriptions() {
        if (!root.api) {
            root.subscriptionsState = "error";
            root.subscriptionsError = "The desktop API bridge is not connected.";
            return;
        }
        root.subscriptionsGeneration += 1;
        const generation = root.subscriptionsGeneration;
        root.subscriptionsState = "loading";
        root.subscriptionsError = "";
        root.api.get("/api/radio/subscriptions", function(response) {
            if (generation !== root.subscriptionsGeneration) return;
            if (!response || response.ok !== true) {
                root.subscriptionsState = "error";
                root.subscriptionsError = root.responseError(response);
                return;
            }
            root.subscriptions = root.arrayPayload(response);
            root.subscriptionsState = "ready";
        });
    }

    function loadStarred() {
        if (!root.api) {
            root.starredState = "error";
            root.starredError = "The desktop API bridge is not connected.";
            return;
        }
        root.starredGeneration += 1;
        const generation = root.starredGeneration;
        root.starredState = "loading";
        root.starredError = "";
        root.api.get("/api/radio/starred", function(response) {
            if (generation !== root.starredGeneration) return;
            if (!response || response.ok !== true) {
                root.starredState = "error";
                root.starredError = root.responseError(response);
                return;
            }
            root.starred = root.arrayPayload(response);
            root.starredState = "ready";
            if (root.activeTab === "starred") root.loadStarredStations();
        });
    }

    function loadStations() {
        stationDebounce.stop();
        if (!root.api) {
            root.stationsState = "error";
            root.stationsError = "The desktop API bridge is not connected.";
            return;
        }
        root.stationsGeneration += 1;
        const generation = root.stationsGeneration;
        root.stationsState = "loading";
        root.stationsError = "";
        const query = { limit: 500, offset: 0 };
        const country = root.stationCountry.trim();
        const search = root.stationQuery.trim();
        if (country.length > 0) query.country = country;
        if (search.length > 0) query.q = search;
        root.fetchStationPages(query, 0, [], generation);
    }

    function fetchStationPages(query, offset, rows, generation, page) {
        if (generation !== root.stationsGeneration) return;
        const requestQuery = {};
        for (const key in query) requestQuery[key] = query[key];
        requestQuery.offset = offset;
        const attempt = page === undefined ? 0 : page;
        root.api.getWithQuery("/api/radio/stations", requestQuery, function(response) {
            if (generation !== root.stationsGeneration) return;
            if (!response || response.ok !== true) {
                root.stationsState = "error";
                root.stationsError = root.responseError(response);
                return;
            }
            const payload = response.data || {};
            const list = Array.isArray(payload.data) ? payload.data : [];
            const combined = rows.concat(list);
            const total = payload.meta && typeof payload.meta.total === "number" ? payload.meta.total : -1;
            const limit = Number(requestQuery.limit) || 500;
            const hasMore = list.length >= limit && (total < 0 || combined.length < total) && combined.length < 5000 && attempt < 10;
            if (hasMore) {
                root.fetchStationPages(query, combined.length, combined, generation, attempt + 1);
                return;
            }
            root.stations = combined;
            root.stationsState = "ready";
        });
    }

    function loadStarredStations() {
        if (!root.api) {
            root.starredStationsState = "error";
            root.starredStationsError = "The desktop API bridge is not connected.";
            return;
        }
        root.starredStationsGeneration += 1;
        const generation = root.starredStationsGeneration;
        root.starredStationsError = "";
        const ids = [];
        for (let i = 0; i < root.starred.length; ++i) {
            const stationId = root.starred[i] && root.starred[i].stationId ? String(root.starred[i].stationId) : "";
            if (stationId.length > 0 && ids.indexOf(stationId) < 0) ids.push(stationId);
        }
        if (ids.length === 0) {
            root.starredStations = [];
            root.starredStationsState = "ready";
            return;
        }
        root.starredStationsState = "loading";
        root.fetchStarredStationChunk(ids, 0, [], generation);
    }

    function fetchStarredStationChunk(ids, start, rows, generation) {
        if (generation !== root.starredStationsGeneration) return;
        if (start >= ids.length) {
            const byId = {};
            for (let i = 0; i < rows.length; ++i) {
                if (rows[i] && rows[i].publicId) byId[String(rows[i].publicId)] = rows[i];
            }
            const ordered = [];
            for (let j = 0; j < ids.length; ++j) {
                if (byId[ids[j]]) ordered.push(byId[ids[j]]);
            }
            root.starredStations = ordered;
            root.starredStationsState = "ready";
            return;
        }
        const chunk = ids.slice(start, start + 100);
        root.api.getWithQuery("/api/radio/stations", {
            publicIds: chunk.join(","),
            limit: chunk.length,
            offset: 0
        }, function(response) {
            if (generation !== root.starredStationsGeneration) return;
            if (!response || response.ok !== true) {
                root.starredStationsState = "error";
                root.starredStationsError = root.responseError(response);
                return;
            }
            const payload = response.data || {};
            const list = Array.isArray(payload.data) ? payload.data : [];
            root.fetchStarredStationChunk(ids, start + chunk.length, rows.concat(list), generation);
        });
    }

    function refreshAll() {
        root.actionError = "";
        root.loadCountries();
        root.loadSubscriptions();
        root.loadStarred();
        if (root.activeTab === "stations" && root.stationsState !== "idle") root.loadStations();
        if (root.activeTab === "starred") root.loadStarredStations();
    }

    function subscriptionFor(code) {
        const wanted = String(code || "").toUpperCase();
        for (let i = 0; i < root.subscriptions.length; ++i) {
            const sub = root.subscriptions[i];
            if (sub && String(sub.countryCode || "").toUpperCase() === wanted) return sub;
        }
        return null;
    }

    function isSubscribed(code) { return root.subscriptionFor(code) !== null; }

    function computeCountryOptions() {
        const options = [{ code: "", label: "All" }];
        const seen = {};
        for (let i = 0; i < root.subscriptions.length; ++i) {
            const sub = root.subscriptions[i];
            const code = sub && sub.countryCode ? String(sub.countryCode).toUpperCase() : "";
            if (code.length > 0 && !seen[code]) {
                seen[code] = true;
                options.push({ code: code, label: code });
            }
        }
        return options;
    }

    function computeVisibleCountries() {
        const filter = root.countryFilter.trim().toLowerCase();
        const list = [];
        for (let i = 0; i < root.countries.length; ++i) {
            const country = root.countries[i];
            if (!country) continue;
            const code = String(country.code || "");
            const name = String(country.name || "");
            if (filter.length > 0
                    && name.toLowerCase().indexOf(filter) < 0
                    && code.toLowerCase().indexOf(filter) < 0) {
                continue;
            }
            list.push(country);
        }
        list.sort(function(a, b) {
            const aSub = root.isSubscribed(a.code) ? 0 : 1;
            const bSub = root.isSubscribed(b.code) ? 0 : 1;
            if (aSub !== bSub) return aSub - bSub;
            const countDiff = Number(b.station_count || 0) - Number(a.station_count || 0);
            if (countDiff !== 0) return countDiff;
            return String(a.name || "").localeCompare(String(b.name || ""));
        });
        return list;
    }

    function toggleCountrySubscription(code) {
        const normalized = String(code || "").toUpperCase();
        if (normalized.length === 0 || root.pendingCountryAction.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        const sub = root.subscriptionFor(normalized);
        root.pendingCountryAction = normalized;
        if (sub) {
            const body = { sourceId: sub.sourceId };
            const callback = function(response) {
                root.pendingCountryAction = "";
                if (!response || response.ok !== true) {
                    root.actionError = "Could not unsubscribe from " + normalized + ": " + root.responseError(response);
                    return;
                }
                const remaining = [];
                for (let i = 0; i < root.subscriptions.length; ++i) {
                    const item = root.subscriptions[i];
                    if (item && String(item.countryCode || "").toUpperCase() !== normalized) remaining.push(item);
                }
                root.subscriptions = remaining;
                root.notice = "Unsubscribed from " + normalized + ".";
                root.loadSubscriptions();
            };
            if (typeof root.api.remove === "function") root.api.remove("/api/radio/subscriptions/" + encodeURIComponent(normalized), body, callback);
            else if (typeof root.api.del === "function") root.api.del("/api/radio/subscriptions/" + encodeURIComponent(normalized), body, callback);
            else {
                root.pendingCountryAction = "";
                root.actionError = "The desktop API bridge does not support DELETE requests.";
            }
        } else {
            root.api.post("/api/radio/subscriptions", { countryCode: normalized }, function(response) {
                root.pendingCountryAction = "";
                if (!response || response.ok !== true) {
                    root.actionError = "Could not subscribe to " + normalized + ": " + root.responseError(response);
                    return;
                }
                const payload = response.data && response.data.data ? response.data.data : null;
                if (payload && typeof payload === "object") {
                    root.subscriptions = root.subscriptions.concat([payload]);
                }
                root.notice = "Subscribed to " + normalized + ".";
                root.loadSubscriptions();
            });
        }
    }

    function refreshCountry(code) {
        const normalized = String(code || "").toUpperCase();
        if (normalized.length === 0 || root.refreshingCountry.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.refreshingCountry = normalized;
        root.api.post("/api/radio/subscriptions/" + encodeURIComponent(normalized) + "/refresh", {}, function(response) {
            root.refreshingCountry = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not refresh " + normalized + ": " + root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : {};
            const synced = payload && payload.synced !== undefined ? String(payload.synced) : "queued";
            root.notice = "Refresh for " + normalized + " is " + synced + ".";
            if (root.activeTab === "stations") root.loadStations();
        });
    }

    function isStarred(stationId) {
        const wanted = String(stationId || "");
        for (let i = 0; i < root.starred.length; ++i) {
            const entry = root.starred[i];
            if (entry && String(entry.stationId || "") === wanted) return true;
        }
        return false;
    }

    function toggleStar(stationOrId) {
        const stationId = typeof stationOrId === "string"
            ? stationOrId : (stationOrId && stationOrId.publicId ? String(stationOrId.publicId) : "");
        if (stationId.length === 0 || root.pendingStationId.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingStationId = stationId;
        if (root.isStarred(stationId)) {
            const callback = function(response) {
                root.pendingStationId = "";
                if (!response || response.ok !== true) {
                    root.actionError = "Could not unstar the station: " + root.responseError(response);
                    return;
                }
                const remaining = [];
                for (let i = 0; i < root.starred.length; ++i) {
                    const entry = root.starred[i];
                    if (entry && String(entry.stationId || "") !== stationId) remaining.push(entry);
                }
                root.starred = remaining;
                const kept = [];
                for (let j = 0; j < root.starredStations.length; ++j) {
                    if (root.starredStations[j] && String(root.starredStations[j].publicId || "") !== stationId) {
                        kept.push(root.starredStations[j]);
                    }
                }
                root.starredStations = kept;
                root.notice = "Station unstarred.";
            };
            if (typeof root.api.remove === "function") root.api.remove("/api/radio/starred/" + encodeURIComponent(stationId), {}, callback);
            else if (typeof root.api.del === "function") root.api.del("/api/radio/starred/" + encodeURIComponent(stationId), {}, callback);
            else {
                root.pendingStationId = "";
                root.actionError = "The desktop API bridge does not support DELETE requests.";
            }
        } else {
            root.api.post("/api/radio/starred", { stationId: stationId }, function(response) {
                root.pendingStationId = "";
                if (!response || response.ok !== true) {
                    root.actionError = "Could not star the station: " + root.responseError(response);
                    return;
                }
                const payload = response.data && response.data.data ? response.data.data : null;
                const entry = payload && typeof payload === "object"
                    ? payload : { stationId: stationId };
                if (!entry.stationId) entry.stationId = stationId;
                root.starred = root.starred.concat([entry]);
                root.notice = "Station starred.";
                if (root.activeTab === "starred") root.loadStarredStations();
            });
        }
    }

    function sortedStreams(station) {
        const streams = station && station.streams && Array.isArray(station.streams)
            ? station.streams.slice() : [];
        streams.sort(function(a, b) {
            return Number(b && b.reliability || 0) - Number(a && a.reliability || 0);
        });
        return streams;
    }

    function musicEngine() {
        return root.controller && root.controller.musicEngine ? root.controller.musicEngine : null;
    }

    function startSession(station, streamUrl) {
        if (!root.api) {
            root.sessionError = "Radio is playing locally, but the server session cannot be updated.";
            return;
        }
        root.api.post("/api/radio/session/start", {
            stationId: station.publicId,
            streamUrl: streamUrl
        }, function(response) {
            if (!response || response.ok !== true) {
                root.sessionError = "Radio is playing locally, but the server session could not be updated: "
                    + root.responseError(response);
                return;
            }
            root.sessionError = "";
        });
    }

    function playStation(station) {
        if (!station) return;
        root.actionError = "";
        root.notice = "";
        root.streamError = "";
        root.sessionError = "";
        const streams = root.sortedStreams(station);
        if (streams.length === 0) {
            root.activeStation = station;
            root.playing = false;
            root.allStreamsFailed = true;
            root.streamError = "This station has no streams.";
            root.actionError = root.streamError;
            return;
        }
        const engine = root.musicEngine();
        if (!engine || typeof engine.playRadioStream !== "function") {
            root.actionError = "Radio playback requires the desktop music engine.";
            return;
        }
        root.playGeneration += 1;
        const generation = root.playGeneration;
        const best = streams[0];
        root.activeStation = station;
        root.activeStreamUrl = best.url;
        root.sortedActiveStreams = streams;
        root.streamFallbackIndex = 0;
        root.allStreamsFailed = false;
        const started = engine.playRadioStream(String(best.url), String(station.name || "Radio"),
                                               String(station.publicId || ""));
        if (started === false) {
            const message = engine.errorMessage && String(engine.errorMessage).length > 0
                ? String(engine.errorMessage) : "The radio stream could not be played.";
            root.handleStreamFailure(message);
            return;
        }
        if (generation !== root.playGeneration) return;
        root.playing = true;
        root.startSession(station, String(best.url));
    }

    function togglePlayStation(station) {
        if (!station) return;
        if (root.activeStation && String(root.activeStation.publicId || "") === String(station.publicId || "")) {
            root.stopStation();
            return;
        }
        root.playStation(station);
    }

    function stopStation() {
        root.playGeneration += 1;
        const engine = root.musicEngine();
        if (engine && typeof engine.stopRadioStream === "function") engine.stopRadioStream();
        else if (engine && typeof engine.stop === "function") engine.stop();
        if (root.api) {
            root.api.post("/api/radio/session/stop", {}, function(response) {
                if (!response || response.ok !== true) {
                    root.actionError = "The local radio stopped, but the server session could not be stopped: "
                        + root.responseError(response);
                }
            });
        }
        root.activeStation = null;
        root.activeStreamUrl = "";
        root.sortedActiveStreams = [];
        root.streamFallbackIndex = 0;
        root.playing = false;
        root.allStreamsFailed = false;
        root.streamError = "";
        root.sessionError = "";
        root.notice = "Radio stopped.";
    }

    function handleStreamFailure(message) {
        if (!root.activeStation) return;
        const streams = root.sortedActiveStreams || [];
        const nextIndex = root.streamFallbackIndex + 1;
        const engine = root.musicEngine();
        if (nextIndex < streams.length && engine && typeof engine.playRadioStream === "function") {
            root.streamFallbackIndex = nextIndex;
            const next = streams[nextIndex];
            root.activeStreamUrl = String(next && next.url || "");
            const started = engine.playRadioStream(root.activeStreamUrl, String(root.activeStation.name || "Radio"),
                                                   String(root.activeStation.publicId || ""));
            if (started !== false) {
                root.playing = true;
                root.allStreamsFailed = false;
                root.streamError = "";
                root.startSession(root.activeStation, root.activeStreamUrl);
                root.notice = "Trying stream " + (nextIndex + 1) + " for " + String(root.activeStation.name || "the station") + ".";
                return;
            }
        }
        root.playing = false;
        root.allStreamsFailed = true;
        root.streamError = message && String(message).length > 0
            ? String(message) : "All streams for this station failed.";
        root.actionError = root.streamError;
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Connections {
        target: root.musicEngine()
        enabled: target !== null
        ignoreUnknownSignals: true
        function onStateChanged() {
            if (!root.activeStation) return;
            const engine = root.musicEngine();
            if (!engine) return;
            const state = engine.state !== undefined ? String(engine.state) : "";
            if (state === "error") {
                root.handleStreamFailure(engine.errorMessage ? String(engine.errorMessage)
                    : "The radio stream could not be played.");
            } else if (state === "playing") {
                if (!root.allStreamsFailed) root.playing = true;
            } else if (state === "idle") {
                if (root.playing) root.playing = false;
            }
        }
    }

    Timer {
        id: stationDebounce
        interval: 300
        repeat: false
        onTriggered: {
            if (root.activeTab === "stations" && root.stationsState !== "idle") root.loadStations();
        }
    }

    onStationQueryChanged: {
        if (root.activeTab === "stations" && root.stationsState !== "idle") stationDebounce.restart();
    }
    onStationCountryChanged: {
        if (root.activeTab === "stations" && root.stationsState !== "idle") stationDebounce.restart();
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            ExtrasPageHeader {
                id: header
                width: parent.width
                title: "Radio"
                subtitle: "Browse internet radio stations from around the world."
                iconName: "radio"
            }

            Item {
                width: parent.width
                height: Math.max(tabStrip.implicitHeight, refreshAllButton.height)

                DesktopTabs {
                    id: tabStrip
                    objectName: "radioTabs"
                    anchors.left: parent.left
                    anchors.right: refreshAllButton.left
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    model: root.tabs
                    currentKey: root.activeTab
                    onTabSelected: function(key) { root.selectTab(key); }
                }

                DesktopButton {
                    id: refreshAllButton
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    text: "Refresh"
                    iconName: "refresh"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.refreshAll()
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            Rectangle {
                objectName: "radioActionError"
                width: parent.width
                height: actionErrorText.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: actionErrorText
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Rectangle {
                objectName: "radioNotice"
                width: parent.width
                height: noticeText.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: noticeText
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Rectangle {
                id: activeStationCard
                objectName: "radioActiveStation"
                width: parent.width
                height: activeRow.implicitHeight + 20
                visible: root.activeStation !== null
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                border.width: 1
                border.color: root.allStreamsFailed ? DesktopTheme.color.destructive : DesktopTheme.color.primary

                Row {
                    id: activeRow
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    anchors.margins: 12
                    spacing: 12

                    Column {
                        width: Math.max(0, parent.width - stopButton.width - 16)
                        spacing: 3

                        Row {
                            spacing: 8

                            DesktopText {
                                text: root.activeStation ? String(root.activeStation.name || "Radio") : ""
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            DesktopBadge {
                                text: root.allStreamsFailed ? "Unavailable" : (root.playing ? "LIVE" : "Loading")
                                variant: root.allStreamsFailed ? "danger" : (root.playing ? "success" : "info")
                            }
                        }

                        DesktopText {
                            width: parent.width
                            text: root.streamError.length > 0 ? root.streamError
                                : (root.sessionError.length > 0 ? root.sessionError
                                    : (root.activeStation ? String(root.activeStation.country || "") : ""))
                            typeRole: DesktopTheme.text.caption
                            color: root.streamError.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    DesktopButton {
                        id: stopButton
                        objectName: "radioStopButton"
                        text: "Stop"
                        size: "sm"
                        variant: "secondary"
                        onClicked: root.stopStation()
                    }
                }
            }

            // Countries tab
            Column {
                width: parent.width
                spacing: 12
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
                    visible: root.countriesState === "loading" || root.subscriptionsState === "loading"
                    running: visible
                    anchors.horizontalCenter: parent.horizontalCenter
                }

                DesktopErrorState {
                    id: countriesErrorState
                    width: parent.width
                    visible: root.countriesState === "error"
                    title: "Could not load radio countries"
                    message: root.countriesError
                    onRetryRequested: root.loadCountries()
                }

                DesktopEmptyState {
                    id: countriesEmptyState
                    width: parent.width
                    visible: root.countriesState === "ready" && root.visibleCountries.length === 0
                    iconName: "browse"
                    title: root.countryFilter.length > 0 ? "No countries match your filter." : "No countries available."
                }

                Flow {
                    id: countriesList
                    objectName: "radioCountriesList"
                    width: parent.width
                    spacing: 12
                    visible: root.countriesState === "ready" && root.visibleCountries.length > 0

                    Repeater {
                        id: countriesRepeater
                        model: root.visibleCountries

                        delegate: Rectangle {
                            readonly property var countryData: modelData
                            readonly property string countryCode: countryData && countryData.code ? String(countryData.code).toUpperCase() : ""
                            readonly property bool subscribed: root.isSubscribed(countryCode)
                            readonly property bool busy: root.pendingCountryAction === countryCode
                            readonly property bool refreshing: root.refreshingCountry === countryCode
                            width: 280
                            height: 126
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
                                        name: "browse"
                                        size: 16
                                        color: subscribed ? DesktopTheme.color.primary : DesktopTheme.color.mutedForeground
                                    }

                                    DesktopText {
                                        width: Math.max(0, parent.width - 30)
                                        text: (countryData && countryData.name ? String(countryData.name) : "") + " (" + countryCode + ")"
                                        typeRole: DesktopTheme.text.bodySm
                                        fontWeight: 500
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                }

                                DesktopText {
                                    width: parent.width
                                    text: String(countryData && countryData.station_count !== undefined ? countryData.station_count : 0)
                                        + ((Number(countryData && countryData.station_count || 0) === 1) ? " station" : " stations")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }

                                Row {
                                    spacing: 6

                                    DesktopButton {
                                        objectName: "radioCountrySubscribe-" + countryCode
                                        text: subscribed ? "Unsubscribe" : "Subscribe"
                                        size: "sm"
                                        variant: subscribed ? "secondary" : "primary"
                                        enabled: !busy
                                        onClicked: root.toggleCountrySubscription(countryCode)
                                    }

                                    DesktopButton {
                                        objectName: "radioCountryRefresh-" + countryCode
                                        text: refreshing ? "Refreshing…" : "Refresh"
                                        size: "sm"
                                        variant: "ghost"
                                        visible: subscribed
                                        enabled: subscribed && !refreshing
                                        onClicked: root.refreshCountry(countryCode)
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Stations tab
            Column {
                width: parent.width
                spacing: 12
                visible: root.activeTab === "stations"

                Row {
                    width: parent.width
                    spacing: 12

                    DesktopTextField {
                        id: stationSearchInput
                        objectName: "radioStationSearch"
                        width: Math.min(320, parent.width * 0.45)
                        placeholderText: "Search stations..."
                        text: root.stationQuery
                        onTextChanged: root.stationQuery = text
                    }

                    Flow {
                        width: Math.max(0, parent.width - stationSearchInput.width - 12)
                        spacing: 6

                        Repeater {
                            model: root.stationCountryOptions

                            delegate: DesktopButton {
                                readonly property string optionCode: modelData && modelData.code !== undefined ? String(modelData.code) : ""
                                readonly property bool active: root.stationCountry.toUpperCase() === optionCode.toUpperCase()
                                text: modelData && modelData.label !== undefined ? String(modelData.label) : optionCode
                                size: "sm"
                                variant: active ? "secondary" : "ghost"
                                onClicked: root.stationCountry = optionCode
                            }
                        }
                    }
                }

                DesktopSpinner {
                    visible: root.stationsState === "loading"
                    running: visible
                    anchors.horizontalCenter: parent.horizontalCenter
                }

                DesktopErrorState {
                    id: stationsErrorState
                    width: parent.width
                    visible: root.stationsState === "error"
                    title: "Could not load radio stations"
                    message: root.stationsError
                    onRetryRequested: root.loadStations()
                }

                DesktopEmptyState {
                    id: stationsEmptyState
                    width: parent.width
                    visible: root.stationsState === "ready" && root.stations.length === 0
                    iconName: "radio"
                    title: (root.stationQuery.trim().length > 0 || root.stationCountry.length > 0)
                        ? "No stations found." : "Search or select a country to browse stations."
                }

                Column {
                    id: stationsList
                    objectName: "radioStationsList"
                    width: parent.width
                    spacing: 8
                    visible: root.stationsState === "ready" && root.stations.length > 0

                    Repeater {
                        id: stationRepeater
                        model: root.stations

                        delegate: RadioStationRow {
                            station: modelData
                            starred: root.isStarred(modelData && modelData.publicId ? String(modelData.publicId) : "")
                            active: root.activeStation !== null && modelData
                                && String(root.activeStation.publicId || "") === String(modelData.publicId || "")
                            playing: root.playing
                            failed: root.allStreamsFailed
                            onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
                            onPlayRequested: function(station) { root.togglePlayStation(station); }
                            onStopRequested: root.stopStation()
                        }
                    }
                }
            }

            // Starred tab
            Column {
                width: parent.width
                spacing: 12
                visible: root.activeTab === "starred"

                DesktopSpinner {
                    visible: root.starredState === "loading" || root.starredStationsState === "loading"
                    running: visible
                    anchors.horizontalCenter: parent.horizontalCenter
                }

                DesktopErrorState {
                    id: starredErrorState
                    width: parent.width
                    visible: root.starredState === "error" || root.starredStationsState === "error"
                    title: "Could not load starred stations"
                    message: root.starredError.length > 0 ? root.starredError : root.starredStationsError
                    onRetryRequested: {
                        root.loadStarred();
                        root.loadStarredStations();
                    }
                }

                DesktopEmptyState {
                    id: starredEmptyState
                    width: parent.width
                    visible: root.starredState === "ready" && root.starredStationsState === "ready"
                        && root.starredStations.length === 0
                    iconName: "star"
                    title: "No starred stations yet."
                    description: "Star stations while browsing to see them here."
                }

                Column {
                    id: starredList
                    objectName: "radioStarredList"
                    width: parent.width
                    spacing: 8
                    visible: root.starredStations.length > 0

                    Repeater {
                        id: starredRepeater
                        model: root.starredStations

                        delegate: RadioStationRow {
                            station: modelData
                            starred: true
                            active: root.activeStation !== null && modelData
                                && String(root.activeStation.publicId || "") === String(modelData.publicId || "")
                            playing: root.playing
                            failed: root.allStreamsFailed
                            onStarToggleRequested: function(stationId) { root.toggleStar(stationId); }
                            onPlayRequested: function(station) { root.togglePlayStation(station); }
                            onStopRequested: root.stopStation()
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: 8
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }

    Component.onCompleted: {
        root.loadCountries();
        root.loadSubscriptions();
        root.loadStarred();
    }
}
