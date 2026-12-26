import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Collapsible facts of a movie: language, runtime, its provider pages and, when it has several, its versions. */
Column {
    id: root
    property var movie: ({})
    property string runtimeText: ""
    /** The videos of the movie. */
    property var versions: []
    property bool expanded: true

    readonly property alias toggleButton: toggle
    readonly property alias versionRepeater: versionRows
    readonly property string languageText: String((root.movie && root.movie.originalLanguage) || "").toUpperCase()

    spacing: 12

    component Fact: Column {
        id: fact
        property string label: ""
        property string value: ""
        spacing: 2

        DesktopText {
            text: fact.label
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            visible: text.length > 0
            text: fact.value
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
        }
    }

    DesktopTextLink {
        id: toggle
        objectName: "movieDetailsToggle"
        text: "Details"
        iconName: root.expanded ? "chevron-up" : "chevron-down"
        Accessible.expandable: true
        Accessible.expanded: root.expanded
        foregroundOverride: hovered ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
        onClicked: root.expanded = !root.expanded
    }

    Flow {
        width: parent.width
        spacing: 32
        visible: root.expanded

        Fact {
            objectName: "movieLanguage"
            visible: value.length > 0
            label: "Language"
            value: root.languageText
        }

        Fact {
            objectName: "movieRuntime"
            visible: value.length > 0
            label: "Runtime"
            value: root.runtimeText
        }

        Fact {
            visible: !!root.movie && !!root.movie.tmdbId
            label: "TMDB"

            DesktopExternalLink {
                objectName: "movieTmdbLink"
                text: "View"
                iconName: "external-link"
                url: "https://www.themoviedb.org/movie/" + (root.movie ? root.movie.tmdbId : "")
            }
        }

        Fact {
            visible: !!root.movie && !!root.movie.imdbId
            label: "IMDb"

            DesktopExternalLink {
                objectName: "movieImdbLink"
                text: "View"
                iconName: "external-link"
                url: "https://www.imdb.com/title/" + (root.movie ? root.movie.imdbId : "")
            }
        }
    }

    Column {
        width: parent.width
        spacing: 4
        visible: root.expanded && root.versions.length > 1

        DesktopText {
            text: "Versions"
            heading: true
            typeRole: DesktopTheme.text.body
            fontWeight: 500
            color: DesktopTheme.color.mutedForeground
        }

        Repeater {
            id: versionRows
            model: DesktopRowModel { items: root.versions; keyField: "label" }
            delegate: Flow {
                readonly property var version: JSON.parse(model.json)
                width: parent.width
                spacing: 12
                readonly property alias labelText: versionLabel
                readonly property alias durationText: versionDuration

                DesktopText {
                    id: versionLabel
                    text: version.label
                    typeRole: DesktopTheme.text.monoSm
                }

                DesktopText {
                    id: versionDuration
                    text: version.lengthText
                    typeRole: DesktopTheme.text.monoSm
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }
    }
}
