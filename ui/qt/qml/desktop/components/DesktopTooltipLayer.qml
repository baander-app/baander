pragma Singleton
import QtQuick

/**
 * The window-level layer that hosts hover tooltips. The desktop shell assigns its
 * top-most pass-through item so tooltip labels escape clipped panels without opening a
 * separate popup surface. In fullscreen, opening a popup over an opaque, unredirected
 * window can make the compositor switch composition paths and flash the non-black UI.
 */
QtObject {
    id: root
    property Item host: null
}
