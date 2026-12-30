import QtQuick
import Baander.Desktop.Components

/** The rows of some episodes. */
Column {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var corrections: null
    property var episodes: []
    property bool namesShow: false
    readonly property alias rows: rows

    width: parent ? parent.width : 0
    spacing: 2

    ArrowGroup {}

    Repeater {
        id: rows
        model: DesktopRowModel { items: root.episodes }
        delegate: PodcastEpisodeRow {
            width: root.width
            episode: JSON.parse(model.json)
            namesShow: root.namesShow
            client: root.client
            controller: root.controller
            router: root.router
            corrections: root.corrections
        }
    }
}
