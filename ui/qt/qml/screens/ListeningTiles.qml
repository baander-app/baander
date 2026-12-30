pragma Singleton
import QtQuick

/** What a MediaTile shows of the client core's books, episodes, shows and stations. Each tile keeps its `source`. */
QtObject {
    readonly property string bookIcon: "audiobook"
    readonly property string podcastIcon: "podcasts"

    function cover(source, title, icon) {
        // The cover of a book can be as tall as that of a printed one.
        return { id: source.publicId || title, title: title, artworkUrl: source.coverUrl || "", whole: true, icon: icon, source: source };
    }

    function book(book, line) {
        return Object.assign(cover(book, book.title, bookIcon), {
            subtitle: line ?? book.authorsText ?? "", detail: book.progressText || "", progress: book.progress || 0
        });
    }

    /** An author or a series. */
    function group(group) {
        return Object.assign(cover(group, group.name, bookIcon), { subtitle: group.authorsText || group.booksText || "",
            detail: group.authorsText ? group.booksText || "" : "" });
    }

    /** An episode among those of other shows. */
    function episode(episode) {
        return Object.assign(cover(episode, episode.title, podcastIcon), {
            subtitle: episode.show ? episode.show.title : "", detail: episode.progressText || "", progress: episode.progress || 0
        });
    }

    function show(show) {
        return Object.assign(cover(show, show.title, podcastIcon), { subtitle: show.author || show.episodesText || "",
            detail: show.author ? show.episodesText || "" : "" });
    }

    function station(station) {
        return { id: station.publicId, title: station.name || "", subtitle: station.placeText || "", source: station };
    }
}
