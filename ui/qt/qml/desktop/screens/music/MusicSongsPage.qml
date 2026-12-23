import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicSongsPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.songs"
    property string title: "Songs"
    property string subtitle: "Browse songs by genre, artist and album."

    readonly property alias columnBrowser: columnBrowser

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        columnBrowser.focusInitial();
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12

        MusicPageHeader {
            width: parent.width
            title: page.title
            subtitle: page.subtitle
        }

        MusicColumnBrowser {
            id: columnBrowser
            width: parent.width
            height: parent.height - 48
            client: page.client
            api: page.api
            controller: page.controller
            router: page.router
            auth: page.auth
        }
    }
}
