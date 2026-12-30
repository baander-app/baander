import QtQuick
import QtQuick.Window
import QtTest
import Baander.Components
import Baander.Desktop.Components

/** An image of one pixel per device pixel fills its artwork, whoever serves it. */
TestCase {
    id: testCase
    name: "ArtworkSize"
    when: windowShown
    width: 320
    height: 200

    Component { id: desktopArtwork; DesktopArtwork { width: 96; height: 96 } }
    Component { id: tvArtwork; ArtworkImage { width: 96; height: 96 } }

    function test_a_cover_is_loaded_at_the_size_it_is_shown_data() {
        return [
            { tag: "desktop, provider", component: desktopArtwork, image: "imageItem", source: "image://sized/cover", ratio: 1 },
            { tag: "desktop, file", component: desktopArtwork, image: "imageItem", source: Qt.resolvedUrl("cover.png"), ratio: Screen.devicePixelRatio },
            { tag: "television, provider", component: tvArtwork, image: "image", source: "image://sized/cover", ratio: 1 },
            { tag: "television, file", component: tvArtwork, image: "image", source: Qt.resolvedUrl("cover.png"), ratio: Screen.devicePixelRatio },
        ];
    }

    function test_a_cover_is_loaded_at_the_size_it_is_shown(data) {
        const artwork = createTemporaryObject(data.component, testCase, { source: String(data.source) });
        const image = artwork[data.image];
        tryCompare(image, "status", Image.Ready);
        compare(artwork.sizeRatio, data.ratio);
        compare(image.implicitWidth, 96 * data.ratio);
    }

    function test_a_whole_picture_is_cut_to_the_corners_only_where_it_reaches_them() {
        const artwork = createTemporaryObject(desktopArtwork, testCase, { source: String(Qt.resolvedUrl("cover.png")), whole: true });
        tryCompare(artwork, "covers", true);
        artwork.width = 144;
        compare(artwork.covers, false);
        artwork.whole = false;
        compare(artwork.covers, true);
    }
}
