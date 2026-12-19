import QtQuick
import Baander.DesktopTheme

/**
 * Small monochrome icon drawn from a glyph, so the desktop kit has no image assets.
 * `name` picks the glyph; `size` is the square side and `color` the glyph colour.
 */
Item {
    id: root
    property string name: ""
    property color color: DesktopTheme.color.foreground
    property int size: 16

    implicitWidth: size
    implicitHeight: size

    readonly property string glyph: root.glyphFor(root.name)

    function glyphFor(iconName) {
        switch (String(iconName || "").toLowerCase()) {
        case "search": return "⌕"
        case "music": return "♪"
        case "movies": return "▶"
        case "tv": return "▣"
        case "podcasts": return "◉"
        case "concerts": return "♫"
        case "ebooks": return "▤"
        case "home": return "⌂"
        case "browse": case "disc": case "albums": return "◎"
        case "artists": case "mic-2": return "♩"
        case "songs": return "♬"
        case "genres": case "tag": return "◇"
        case "playlists": case "list-music": return "☰"
        case "favorites": case "star": return "★"
        case "radio": return "◈"
        case "recommended": case "sparkles": return "✦"
        case "settings": return "⚙"
        case "equalizer": case "sliders-horizontal": return "⚌"
        case "admin": case "shield": return "⛨"
        case "party": case "users": return "☷"
        case "chevron-down": return "▾"
        case "chevron-up": return "▴"
        case "chevron-left": return "◂"
        case "chevron-right": return "▸"
        case "close": return "✕"
        case "menu": return "≡"
        case "check": return "✓"
        case "plus": return "+"
        case "play": return "▶"
        case "pause": return "❚❚"
        case "previous": return "◀◀"
        case "next": return "▶▶"
        case "volume": return "◖))"
        case "mute": return "◖×"
        case "shuffle": return "⤨"
        case "repeat": return "↻"
        case "repeat-one": return "↻¹"
        case "queue": return "☰"
        case "lyrics": return "¶"
        case "details": case "info": return "ⓘ"
        case "fullscreen": return "⛶"
        case "collapse": return "«"
        case "expand": return "»"
        case "warning": return "⚠"
        case "error": return "✕"
        case "refresh": return "↻"
        case "clock": return "◷"
        case "download": return "↓"
        case "book": return "▤"
        case "book-open": return "▥"
        case "layers": return "▤"
        case "trending-up": return "↗"
        case "bookmark": return "❏"
        case "edit": return "✎"
        case "trash": return "⌫"
        case "more": return "⋯"
        case "bell": case "notifications": return "🔔"
       default: return "•"
        }
    }

    Text {
        anchors.centerIn: parent
        width: root.width
        height: root.height
        text: root.glyph
        color: root.color
        font.family: DesktopTheme.font.ui
        font.pixelSize: root.size
        horizontalAlignment: Text.AlignHCenter
        verticalAlignment: Text.AlignVCenter
        elide: Text.ElideNone
        wrapMode: Text.NoWrap
    }
}
