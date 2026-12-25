import QtQuick
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * What the sidebar lists for each media type: the sections the account has saved, or the default ones. A media
 * type is read when it is first shown, and stays until `reload`. A read that failed is made again on the next visit.
 * Television also has the member's libraries.
 */
Item {
    id: root

    property var client: null
    /** The media type that is shown. */
    property string mediaMode: "music"
    /** The sections by media type, as far as they were read. */
    property var loaded: ({})
    /** The media type that was read last. */
    property string asked: ""
    property var defaults: ({})

    readonly property bool failed: root.asked === root.mediaMode && sectionsRead.errorMessage.length > 0
    readonly property string errorMessage: root.failed ? sectionsRead.errorMessage : ""
    /** The account may not change its sidebar. */
    readonly property bool refused: root.failed && (sectionsRead.denied || sectionsRead.notFound)

    /** Those with something to show. */
    readonly property var mediaTypes: typesRead.value ? typesRead.value.types : []
    readonly property var mediaIcons: ({
        music: "music", movies: "movies", tv: "tv",
        podcasts: "podcasts", concerts: "concerts", ebooks: "ebooks"
    })

    /** Nobody can customize this section, so it stands beside those that the server stores. */
    readonly property var tvLibraries: ({
        id: "tv-member-libraries", label: "TV libraries", type: "navigation",
        items: librariesRead.rows.map(library => ({
            id: library.publicId, type: "page_link", label: library.name, icon: "tv",
            config: { route: "/tv/shows?library=" + encodeURIComponent(library.publicId), library: library.publicId }
        }))
    })

    function sectionsFor(media) {
        const sections = root.loaded[media] || root.defaults[media] || []
        return media === "tv" && root.tvLibraries.items.length > 0 ? [...sections, root.tvLibraries] : sections
    }

    function load(media) {
        if (root.loaded[media]) return
        if (root.asked !== media) root.asked = media
        else if (!sectionsRead.loading) sectionsRead.retry()
    }

    function reload() {
        if (root.asked === root.mediaMode) sectionsRead.retry()
        else root.asked = root.mediaMode
    }

    /** Drops what was read for the previous account. */
    function restart() {
        root.loaded = ({})
        typesRead.retry()
        root.reload()
    }

    function keepAnswer() {
        if (!sectionsRead.value) return
        const sections = sectionsRead.errorMessage.length === 0 ? sectionsRead.value.sections : null
        root.loaded = Object.assign({}, root.loaded, { [root.asked]: sections })
    }

    function labelForMedia(media) {
        return names.labelForMedia(media)
    }

    function iconForMedia(media) {
        return root.mediaIcons[media] || "music"
    }

    function routeForItem(item) {
        return names.routeForItem(item)
    }

    function displayIcon(name) {
        return names.displayIcon(name)
    }

    SettingsSidebarSchemas {
        id: names
    }

    ClientActions {
        id: actions
        client: root.client
        onClientChanged: {
            const defaults = {}
            for (const media of names.mediaTypes) {
                actions.call("sidebar.defaults", { mediaType: media }, reply => { defaults[media] = reply.ok ? reply.value.sections : [] })
            }
            root.defaults = defaults
        }
    }

    ClientRead {
        id: typesRead
        client: root.client
        name: "library.mediaTypes"
        active: root.visible
    }

    ClientRead {
        id: librariesRead
        client: root.client
        name: "series.libraries"
        active: root.visible && root.mediaMode === "tv"
    }

    ClientRead {
        id: sectionsRead
        client: root.client
        name: "sidebar.sections"
        parameters: ({ mediaType: root.asked })
        active: root.visible && root.asked.length > 0
        // Only `reload` reads again.
        held: true
        onLoadingChanged: if (!sectionsRead.loading) root.keepAnswer()
    }
}
