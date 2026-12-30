import QtQuick
import Baander.Desktop.Components

/** The genres of the music, each of which leads to its albums. */
FocusScope {
    id: root
    objectName: "genresScreen"
    /** The client core's names for the member who listens. */
    property var client: null

    readonly property var genres: read.rows.map(genre => ({ publicId: genre.publicId, title: genre.name, slug: genre.slug }))
        .sort((a, b) => a.title.localeCompare(b.title))
    readonly property bool ready: !stateView.isNeeded
    readonly property alias page: page
    readonly property alias stateView: stateView

    signal genreActivated(string slug, string name)

    function focusInitial() {
        if (!root.ready || !page.focusInitial()) stateView.focusInitial();
    }

    /** The page is there, or has gone. */
    function keepFocus() {
        if (root.visible && root.activeFocus) root.focusInitial();
    }

    onReadyChanged: Qt.callLater(root.keepFocus)

    ClientRead {
        id: read
        client: root.client
        name: "library.genres"
    }

    MusicPage {
        id: page
        anchors.fill: parent
        visible: root.ready
        title: "Genres"
        list.items: root.genres
        list.hasCovers: false
        list.onItemActivated: index => root.genreActivated(root.genres[index].slug, root.genres[index].title)
    }

    ReadState {
        id: stateView
        objectName: "genresState"
        anchors.fill: parent
        read: read
        isEmpty: read.empty
        emptyHeading: "There are no genres yet"
        emptyMessage: "The genres of the music in the library stand here."
    }
}
