pragma Singleton
import QtQuick

/** The routes of podcasts. */
QtObject {
    id: root
    readonly property string home: "/podcasts"
    readonly property string shows: "/podcasts/shows"

    function show(showId) { return root.shows + "/" + encodeURIComponent(showId); }
    function episode(episodeId) { return "/podcasts/episodes/" + encodeURIComponent(episodeId); }
    function showsNamed(words) { return root.shows + "?q=" + encodeURIComponent(words); }
}
