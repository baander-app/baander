import QtQuick
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * What the sidebar lists for each media type: the sections the account has saved, or the default ones, as the client
 * core shows them to this account. A media type is read when it is first shown, and stays until `reload`. A read that
 * failed is made again on the next visit.
 */
Item {
    id: root

    property var client: null
    /** The media type that is shown. */
    property string mediaMode: "music"
    property bool isGuest: false
    /** The sections by media type, as far as they were read. */
    property var loaded: ({})
    /** The media type that was read last. */
    property string asked: ""
    property var defaults: ({})
    /** The icons of the entries in `defaults`, by their IDs. */
    readonly property var ownIcons: {
        const icons = {}
        for (const sections of Object.values(root.defaults)) {
            for (const section of sections) for (const item of section.items) icons[item.id] = item.icon
        }
        return icons
    }

    readonly property bool failed: root.asked === root.mediaMode && sectionsRead.errorMessage.length > 0
    readonly property string errorMessage: root.failed ? sectionsRead.errorMessage : ""
    /** The account may not change its sidebar. */
    readonly property bool refused: root.failed && (sectionsRead.denied || sectionsRead.notFound)

    /** Those with something to show. */
    readonly property var mediaTypes: typesRead.value ? typesRead.value.types : []
    /** Of the media type Reading, whether there are `issues` and `books`. */
    readonly property var readingKinds: typesRead.value && typesRead.value.reading ? typesRead.value.reading : ({ issues: true, books: false })
    readonly property var mediaIcons: ({
        music: "music", movies: "movies", tv: "tv",
        podcasts: "podcasts", audiobooks: "audiobook", concerts: "concerts", ebooks: "ebooks"
    })

    /** What `name` of the client core answers without asking the server, or null without a client. */
    function ask(name, parameters) {
        let answer = null
        if (actions.client) actions.call(name, parameters, reply => { answer = reply.value })
        return answer
    }

    function sectionsFor(media) {
        const answer = root.ask("sidebar.shown", {
            sections: root.loaded[media] || root.defaults[media] || [],
            guest: root.isGuest,
            tvLibraries: media === "tv" ? librariesRead.rows : []
        })
        return answer ? answer.sections : []
    }

    /** The path whose entry stands for the page at this one. */
    function placeOf(path) { return root.ask("sidebar.place", { path: path })?.path ?? path; }

    /** The links at the bottom of the sidebar. */
    function pinnedLinks(admin) {
        const answer = root.ask("sidebar.pinned", { admin: admin })
        return answer ? answer.links : []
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

    /** An entry that comes with its media type has the icon of now, because a saved sidebar can name an older one. */
    function iconFor(item) {
        return root.ownIcons[item.id] || String(item.icon || "disc")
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
                const answer = root.ask("sidebar.defaults", { mediaType: media })
                defaults[media] = answer ? answer.sections : []
            }
            root.defaults = defaults
        }
    }

    ClientRead {
        id: typesRead
        client: root.client
        name: "library.mediaTypes"
        parameters: ({ reading: true })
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
