import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The music library in one of six views. The route can name the view, and this device keeps the last one chosen. */
FocusScope {
    id: page
    objectName: "musicBrowsePage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.browse"
    property string title: "Browse Music"
    property string subtitle: "Browse the music catalog by category."

    readonly property var modes: [
        { key: "grid", label: "Grid", icon: "grid", component: gridView },
        { key: "list", label: "List", icon: "list", component: listView },
        { key: "columns", label: "Columns", icon: "columns", component: columnsView },
        { key: "timeline", label: "Timeline", icon: "clock", component: timelineView },
        { key: "activity", label: "Activity", icon: "activity", component: activityView },
        { key: "discover", label: "Discover", icon: "sparkles", component: discoverView }
    ]
    property string viewMode: {
        const wanted = page.router && page.router.query && page.router.query.view
            ? String(page.router.query.view) : String(views.recall("browseView", ""));
        return page.modes.some(mode => mode.key === wanted) ? wanted : "grid";
    }

    /** The view on show. */
    readonly property alias view: viewLoader.item
    readonly property alias toolbar: toolbar
    readonly property alias refreshButton: refreshButton

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (page.view && typeof page.view.focusInitial === "function") page.view.focusInitial();
        else page.forceActiveFocus();
    }

    function setViewMode(key) {
        if (page.viewMode === key) return;
        // The remembered scroll position is that of the view being left.
        if (page.router && typeof page.router.remember === "function") page.router.remember("position", null);
        page.viewMode = key;
        views.remember("browseView", key);
    }

    DesktopViewMemory {
        id: views
        auth: page.auth
    }

    Component { id: gridView; MusicBrowseGrid { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }
    Component { id: listView; MusicBrowseList { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }
    Component { id: columnsView; MusicColumnBrowser { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }
    Component { id: timelineView; MusicBrowseTimeline { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }
    Component { id: activityView; MusicBrowseActivity { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }
    Component { id: discoverView; MusicBrowseDiscover { client: page.client; api: page.api; controller: page.controller; router: page.router; auth: page.auth } }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        id: top
        x: 24
        y: 24
        width: parent.width - 48
        spacing: 12

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle

            DesktopButton {
                id: refreshButton
                objectName: "musicBrowseRefresh"
                visible: page.viewMode === "discover"
                text: "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                onClicked: page.view.read.retry()
            }
        }

        Flow {
            id: toolbar
            objectName: "musicBrowseToolbar"
            width: parent.width
            spacing: 6

            Repeater {
                model: page.modes

                delegate: DesktopButton {
                    required property var modelData
                    objectName: "musicBrowseMode-" + modelData.key
                    text: modelData.label
                    iconName: modelData.icon
                    size: "sm"
                    variant: page.viewMode === modelData.key ? "secondary" : "ghost"
                    onClicked: page.setViewMode(modelData.key)
                }
            }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Loader {
        id: viewLoader
        anchors.top: top.bottom
        anchors.topMargin: 12
        anchors.bottom: parent.bottom
        x: 24
        width: parent.width - 48
        focus: true
        sourceComponent: page.modes.find(mode => mode.key === page.viewMode).component
    }
}
