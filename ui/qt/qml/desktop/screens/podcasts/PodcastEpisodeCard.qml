import QtQuick
import Baander.DesktopTheme

/** An episode that the member has started, or the next one of a show, where a press goes on listening. */
PreviewCard {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var corrections: null
    property var episode: ({})

    readonly property alias actions: actions

    kind: "podcastEpisode"
    itemId: String(root.episode.publicId || "")
    coverSource: String(root.episode.coverUrl || "")
    coverIcon: "podcasts"
    coverColor: DesktopTheme.color.muted
    coverRatio: 1
    name: String(root.episode.title || "")
    lines: [root.episode.show ? root.episode.show.title : "", root.episode.progressText]
    actText: actions.playText
    positionKey: "continue:" + root.itemId

    onOpened: actions.open()
    onActed: actions.play()
    onMenuRequested: (x, y) => actions.openMenu(root, x, y)

    PodcastEpisodeActions {
        id: actions
        client: root.client
        controller: root.controller
        router: root.router
        episode: root.episode
        corrections: root.corrections
    }
}
