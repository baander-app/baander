pragma Singleton
import QtQuick

/** The routes of podcasts, and what the pages say while there are none. */
QtObject {
    id: root
    readonly property string home: "/podcasts"
    readonly property string shows: "/podcasts/shows"
    readonly property string howEpisodesArrive: "Put episodes into the folder of a podcast library, or let a download program do that, and scan the library. "
        + "Bånder does not subscribe to podcasts itself."

    function show(showId) { return root.shows + "/" + encodeURIComponent(showId); }
    function episode(episodeId) { return "/podcasts/episodes/" + encodeURIComponent(episodeId); }
    function showsNamed(words) { return root.shows + "?q=" + encodeURIComponent(words); }
}
