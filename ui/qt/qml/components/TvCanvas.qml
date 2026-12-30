pragma Singleton
import QtQuick

/** How much larger than laid out the pages of the TV mode are drawn: they lie on a canvas as high as 1080 pixels, which fills any screen. */
QtObject {
    property real factor: 1
}
