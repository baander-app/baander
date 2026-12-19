import QtQuick
import Baander.Desktop.Screens

/**
 * Sidebar schemas per media type: the web defaults from SettingsSidebarSchemas plus any
 * loaded `/api/user/sidebar-config/{mediaType}` schema applied per media mode.
 */
QtObject {
    id: root

    property var loadedSchemas: ({})
    property int revision: 0
    readonly property SettingsSidebarSchemas defaultSchemas: SettingsSidebarSchemas {}

    readonly property var mediaTypes: defaultSchemas.mediaTypes
    readonly property var mediaLabels: defaultSchemas.mediaLabels
    readonly property var mediaIcons: ({
        music: "music", movies: "movies", tv: "tv",
        podcasts: "podcasts", concerts: "concerts", ebooks: "ebooks"
    })
    readonly property var schemas: {
        root.revision
        const map = {}
        for (let i = 0; i < root.mediaTypes.length; ++i) {
            const media = root.mediaTypes[i]
            map[media] = root.schemaFor(media)
        }
        return map
    }

    function isMedia(media) {
        return root.mediaTypes.indexOf(String(media)) >= 0
    }

    function defaultSchema(media) {
        return root.defaultSchemas.defaultSchema(media)
    }

    function schemaFor(media) {
        root.revision
        if (root.loadedSchemas && root.loadedSchemas[media]) return root.loadedSchemas[media]
        return root.defaultSchemas.defaultSchema(media)
    }

    function sectionsFor(media) {
        return root.schemaFor(media).sections || []
    }

    function applySchema(media, schema) {
        if (!root.isMedia(media) || !schema || !Array.isArray(schema.sections)) return false
        const next = {}
        for (const key in root.loadedSchemas) next[key] = root.loadedSchemas[key]
        next[media] = {
            mediaType: media,
            sections: root.defaultSchemas.clone(schema.sections)
        }
        root.loadedSchemas = next
        root.revision++
        return true
    }

    function resetSchema(media) {
        const next = {}
        for (const key in root.loadedSchemas) {
            if (key !== media) next[key] = root.loadedSchemas[key]
        }
        root.loadedSchemas = next
        root.revision++
    }

    function labelForMedia(media) {
        return root.defaultSchemas.labelForMedia(media)
    }

    function iconForMedia(media) {
        return root.mediaIcons[media] || "music"
    }

    function routeForItem(item) {
        return root.defaultSchemas.routeForItem(item)
    }

    function displayIcon(name) {
        return root.defaultSchemas.displayIcon(name)
    }
}
