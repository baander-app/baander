import QtQuick

/** Desktop TV browse route; mirrors the web TV series browser. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "tv.browse"
    property string title: "Browse TV"
    readonly property alias browser: browserItem
    readonly property alias selfNavigating: browserItem.selfNavigating

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }
    function load() { browserItem.load(); }

    TvSeriesBrowser {
        id: browserItem
        anchors.fill: parent
        focus: true
        client: root.client
        api: root.api
        controller: root.controller
        auth: root.auth
        router: root.router
        params: root.params
        route: root.route
        heading: root.title
    }
}
