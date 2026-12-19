import QtQuick
import QtTest
import Baander.Theme
import Baander.Qualify

TestCase {
    id: testCase
    name: "QualifyScreen"
    when: windowShown
    width: 1920
    height: 1080

    Component {
        id: screenComponent

        QualifyScreen {
            width: 1920
            height: 1080
        }
    }

    readonly property var fixture: [
        { id: "hdr10-boot", name: "HDR10 output at cold boot", status: "PASS",
          detail: "HDR10 output active; KWin output state: HDMI-A-1 3840x2160@60.000 Hz; HDR enabled" },
        { id: "hdr10-refresh-cycle", name: "HDR10 output across 23.976 and 60 Hz switch", status: "FAIL",
          detail: "HDR10 output unavailable: HDR10 output is not active; KWin output state: HDMI-A-1 3840x2160@23.976 Hz; HDR disabled" },
        { id: "gamepad", name: "Gamepad", status: "SKIP",
          detail: "No gamepad detected (no /dev/input/event* devices)." }
    ]

    function rows(count) {
        const result = [];
        for (let i = 0; i < count; ++i) {
            result.push({
                id: "check-" + i,
                name: "Qualification check " + i,
                status: i % 3 === 0 ? "PASS" : (i % 3 === 1 ? "FAIL" : "SKIP"),
                detail: "Observed detail for check " + i
            });
        }
        return result;
    }

    function createScreen(properties) {
        return createTemporaryObject(screenComponent, testCase.Window.window.contentItem, properties);
    }

    function test_rows_render_status_name_and_detail_readable_from_the_couch() {
        const screen = createScreen({
            results: fixture,
            overallStatus: "FAIL",
            summaryText: "1 passed · 1 failed · 1 skipped"
        });
        verify(screen !== null);
        wait(0);

        compare(screen.count, 3);
        compare(screen.titleText.text, "Bånder TV qualification");
        compare(screen.overallText.text, "FAIL");
        compare(screen.summaryLabel.text, "1 passed · 1 failed · 1 skipped");
        verify(screen.titleText.font.pixelSize >= Theme.text.minimumSize);
        verify(screen.overallText.font.pixelSize >= Theme.text.minimumSize);
        verify(screen.summaryLabel.font.pixelSize >= Theme.text.minimumSize);

        compare(screen.rowRepeater.count, 3);
        const passed = screen.rowRepeater.itemAt(0);
        const failed = screen.rowRepeater.itemAt(1);
        const skipped = screen.rowRepeater.itemAt(2);
        verify(passed !== null && failed !== null && skipped !== null);

        compare(passed.statusText.text, "PASS");
        compare(passed.nameText.text, "HDR10 output at cold boot");
        verify(passed.detailText.text.indexOf("HDMI-A-1 3840x2160@60.000 Hz") >= 0);
        verify(passed.nameText.font.pixelSize >= Theme.text.minimumSize);
        verify(passed.detailText.font.pixelSize >= Theme.text.minimumSize);
        verify(passed.statusText.font.pixelSize >= Theme.text.minimumSize);

        compare(failed.statusText.text, "FAIL");
        compare(failed.nameText.text, "HDR10 output across 23.976 and 60 Hz switch");
        verify(failed.detailText.text.indexOf("HDR disabled") >= 0);
        compare(skipped.statusText.text, "SKIP");
        compare(skipped.nameText.text, "Gamepad");
        verify(skipped.detailText.text.indexOf("No gamepad detected") >= 0);

        verify(!Qt.colorEqual(passed.statusBadgeColor, failed.statusBadgeColor));
        verify(!Qt.colorEqual(failed.statusBadgeColor, skipped.statusBadgeColor));

        screen.focusInitial();
        wait(0);
        verify(passed.activeFocus);
        verify(passed.focusRing.visible);
        verify(failed.focusRing !== undefined);
        verify(!failed.focusRing.visible);
    }

    function test_arrow_keys_move_focus_and_back_dismisses() {
        const screen = createScreen({
            results: rows(12),
            overallStatus: "FAIL",
            summaryText: "4 passed · 4 failed · 4 skipped"
        });
        verify(screen !== null);
        let dismissed = 0;
        screen.dismissed.connect(function() { dismissed += 1; });
        screen.focusInitial();
        wait(0);

        compare(screen.currentIndex, 0);
        verify(screen.rowRepeater.itemAt(0).activeFocus);
        keyClick(Qt.Key_Down);
        wait(0);
        compare(screen.currentIndex, 1);
        verify(screen.rowRepeater.itemAt(1).activeFocus);
        verify(screen.rowRepeater.itemAt(1).focusRing.visible);

        keyClick(Qt.Key_PageDown);
        wait(0);
        compare(screen.currentIndex, 5);
        verify(screen.rowRepeater.itemAt(5).activeFocus);
        keyClick(Qt.Key_Up);
        wait(0);
        compare(screen.currentIndex, 4);

        keyClick(Qt.Key_Escape);
        wait(0);
        compare(dismissed, 1);
    }

    function test_empty_results_still_shows_the_title() {
        const screen = createScreen({ results: [], overallStatus: "PASS", summaryText: "0 passed · 0 failed · 0 skipped" });
        verify(screen !== null);
        wait(0);
        compare(screen.count, 0);
        compare(screen.titleText.text, "Bånder TV qualification");
        compare(screen.overallText.text, "PASS");
        compare(screen.rowRepeater.count, 0);
    }
}
