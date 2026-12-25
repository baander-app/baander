import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The credit a metadata provider requires beside a title matched with it; other sources need none. */
Flow {
    id: root
    /** The title's `metadataSource`. */
    property string provider: ""

    readonly property alias noticeText: noticeLabel
    readonly property Item link: root.provider === "tvdb" ? tvdbLink : tmdbLink

    visible: root.provider === "tmdb" || root.provider === "tvdb"
    spacing: 8

    DesktopExternalLink {
        id: tmdbLink
        objectName: "tmdbLink"
        visible: root.provider === "tmdb"
        width: 80
        Accessible.name: "The Movie Database"
        url: "https://www.themoviedb.org"

        Image {
            objectName: "tmdbLogo"
            anchors.verticalCenter: parent.verticalCenter
            width: 80
            height: 11
            sourceSize: Qt.size(160, 22)
            source: "tmdb-logo.svg"
        }
    }

    DesktopText {
        id: noticeLabel
        width: Math.min(implicitWidth, root.width)
        topPadding: Math.max(0, (tmdbLink.height - typeRole.size * typeRole.lineHeight) / 2)
        text: root.provider === "tvdb" ? "Metadata provided by"
            : "This product uses the TMDB API but is not endorsed or certified by TMDB."
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    DesktopExternalLink {
        id: tvdbLink
        objectName: "tvdbLink"
        visible: root.provider === "tvdb"
        text: "TheTVDB.com"
        url: "https://thetvdb.com"
    }
}
