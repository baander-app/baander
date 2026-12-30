import QtQuick

/** What a member does with an episode, and the correction that an administrator makes. */
ListeningActions {
    id: root
    /** The episode as the client core describes it, or null. */
    property var episode: null
    /** The `PodcastCorrections` of the page, or null where the menu offers none. */
    property var corrections: null

    item: root.episode
    markName: "podcasts.setFinished"
    markId: "episodeId"
    path: root.episode ? PodcastRoutes.episode(root.episode.publicId) : ""
    links: root.episode ? [{ id: "show", label: "Open show", path: PodcastRoutes.show(root.episode.show.publicId) }] : []
    choices: root.corrections && root.corrections.offered ? root.corrections.episodeChoices : []
    onCorrectionRequested: id => root.corrections.start(id, root.episode)
}
