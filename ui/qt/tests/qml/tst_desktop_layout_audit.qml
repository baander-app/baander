import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopLayoutAudit"
    when: windowShown
    width: 1440
    height: 900

    function cleanup() {
        DesktopTheme.applyTheme("dark", "violet");
    }

    function findByProperty(item, property, value) {
        if (!item) return null;
        if (item[property] === value) return item;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) {
            const found = findByProperty(children[i], property, value);
            if (found) return found;
        }
        return null;
    }

    function auditVisibleText(item) {
        if (!item || item.visible === false) return;
        if (item.text !== undefined && item.font !== undefined && item.elide !== undefined) {
            const text = String(item.text || "");
            if (text.length > 0 && item.width > 0 && item.height > 0
                    && item.wrapMode !== Text.NoWrap && item.elide === Text.ElideNone
                    && item.maximumLineCount === 0) {
                verify(!item.truncated,
                       "wrapped text clipped: " + text + " (" + item.width + "x" + item.height + ")");
                verify(item.height + 1 >= item.implicitHeight,
                       "wrapped text height " + item.height + " < implicit " + item.implicitHeight);
            }
        }
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) auditVisibleText(children[i]);
    }

    function hexChannels(value) {
        const match = /^#([0-9a-fA-F]{6})$/.exec(String(value));
        if (!match) return null;
        return [
            parseInt(match[1].slice(0, 2), 16) / 255,
            parseInt(match[1].slice(2, 4), 16) / 255,
            parseInt(match[1].slice(4, 6), 16) / 255
        ];
    }

    function luminance(color) {
        const channels = hexChannels(color);
        if (channels === null) return NaN;
        const channel = value => value <= 0.03928 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
        return 0.2126 * channel(channels[0]) + 0.7152 * channel(channels[1]) + 0.0722 * channel(channels[2]);
    }

    function contrast(first, second) {
        const a = luminance(first);
        const b = luminance(second);
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    }

    Component {
        id: iconComponent
        DesktopIcon { name: "warning" }
    }

    function test_icon_tones_resolve_theme_colors_and_follow_moods() {
        const icon = createTemporaryObject(iconComponent, testCase.Window.window.contentItem);
        verify(icon !== null);

        icon.tone = "warning";
        wait(0);
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.warning));
        icon.tone = "danger";
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.destructive));
        icon.tone = "success";
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.success));
        icon.tone = "onPrimary";
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.primaryForeground));

        icon.tone = "warning";
        const darkWarning = String(icon.color);
        DesktopTheme.applyTheme("warm", "amber");
        wait(0);
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.warning));
        verify(String(icon.color) !== darkWarning);
        verify(Qt.colorEqual(DesktopTheme.color.background, DesktopTheme.moodPalettes.warm.background));
    }

    Component {
        id: errorStateComponent
        DesktopErrorState {
            width: 320
            title: "Unavailable"
            message: "Try again"
        }
    }

    function test_error_state_warning_icon_uses_warning_tone() {
        const state = createTemporaryObject(errorStateComponent, testCase.Window.window.contentItem);
        verify(state !== null);
        wait(0);
        const icon = findByProperty(state, "name", "warning");
        verify(icon !== null);
        compare(icon.tone, "warning");
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.warning));
        DesktopTheme.applyTheme("warm", "amber");
        wait(0);
        verify(Qt.colorEqual(icon.color, DesktopTheme.color.warning));
        verify(!Qt.colorEqual(icon.color, DesktopTheme.color.destructive));
    }

    function test_semantic_theme_palettes_meet_contrast_targets() {
        const pairs = [
            ["foreground", "card"],
            ["foreground", "background"],
            ["mutedForeground", "card"],
            ["mutedForeground", "background"],
            ["cardForeground", "card"],
            ["popoverForeground", "popover"],
            ["primaryForeground", "primary"],
            ["secondaryForeground", "secondary"],
            ["destructiveForeground", "destructive"],
            ["successForeground", "success"],
            ["warningForeground", "warning"],
            ["infoForeground", "info"],
            ["accentText", "background"]
        ];
        for (const fill of ["hover", "pressed", "selected"])
            for (const text of ["foreground", "stateAccentText", "stateMutedForeground", "stateDestructive"])
                pairs.push([text, fill]);
        const moods = DesktopTheme.moodNames;
        const accents = DesktopTheme.accentNames;
        for (let m = 0; m < moods.length; ++m) {
            for (let a = 0; a < accents.length; ++a) {
                const palette = DesktopTheme.palettes[moods[m]][accents[a]];
                for (let p = 0; p < pairs.length; ++p) {
                    const ratio = contrast(palette[pairs[p][0]], palette[pairs[p][1]]);
                    verify(ratio >= 4.5,
                           moods[m] + "/" + accents[a] + " " + pairs[p][0] + " on " + pairs[p][1]
                           + " contrast " + ratio.toFixed(2));
                }
            }
        }
    }

    Component {
        id: coverComponent
        MusicCoverCard {
            width: 168
            height: implicitHeight
            title: "A very long album title that elides inside the card"
            subtitle: "Artist One, Artist Two"
            subtitle2: "2024"
        }
    }

    function test_music_cover_card_height_includes_all_caption_lines() {
        const card = createTemporaryObject(coverComponent, testCase.Window.window.contentItem);
        verify(card !== null);
        wait(0);
        verify(card.height + 0.5 >= card.implicitHeight);
        verify(card.titleText.y + card.titleText.height <= card.height + 0.5);
        verify(card.subtitleText.y + card.subtitleText.height <= card.height + 0.5);
        const second = findByProperty(card, "text", "2024");
        verify(second !== null);
        verify(second.y + second.height <= card.height + 0.5);
        auditVisibleText(card);
    }

    Component {
        id: musicHeaderComponent
        DesktopPageHeader {
            title: "Albums with a long library title"
            subtitle: "Recently played, new music and playlists."
            DesktopTextField { width: 190; placeholderText: "Search albums..." }
            DesktopButton { text: "Search"; size: "sm" }
            DesktopComboBox { width: 140; options: ["A", "B"] }
            DesktopComboBox { width: 140; options: ["A", "B"] }
            DesktopButton { text: "List"; size: "sm"; variant: "ghost" }
        }
    }

    function test_music_page_header_separates_title_and_actions_at_narrow_widths() {
        const header = createTemporaryObject(musicHeaderComponent, testCase.Window.window.contentItem, {
            width: 392
        });
        verify(header !== null);
        wait(0);
        verify(header.actionsInline === false);
        verify(header.actionRow.width <= header.width + 0.5);
        verify(header.titleRow.y + header.titleRow.height <= header.actionRow.y + 0.5);
        verify(header.height >= header.actionRow.y + header.actionRow.height);
        verify(header.actionRow.x >= 0);
        auditVisibleText(header);

        header.width = 1200;
        wait(0);
        verify(header.actionsInline === true);
        verify(header.titleRow.x + header.titleRow.width <= header.actionRow.x + 0.5);
        verify(header.actionRow.x + header.actionRow.width <= header.width + 0.5);

        header.width = 575;
        wait(0);
        verify(header.actionsInline === false);
        verify(header.actionRow.width <= header.width + 0.5);
        verify(header.actionRow.height < 120,
               "actions must wrap by row instead of collapsing into one narrow column");
        verify(header.height >= header.actionRow.y + header.actionRow.height);
        auditVisibleText(header);
    }

    Component {
        id: itemHeaderComponent
        DesktopPageHeader {
            width: 808
            backVisible: true
            artworkIcon: "playlists"
            subtitle: "92 songs"
            DesktopButton { text: "Play all"; iconName: "play"; size: "sm" }
            DesktopButton { text: "Add song"; iconName: "plus"; size: "sm" }
            DesktopButton { text: "Share"; iconName: "users"; size: "sm" }
        }
    }

    function test_the_actions_of_a_header_make_way_for_a_long_title() {
        const header = createTemporaryObject(itemHeaderComponent, testCase.Window.window.contentItem, { title: "Evening" });
        waitForItemPolished(header);
        const titleX = () => header.titleText.mapToItem(header, 0, 0).x;
        verify(header.actionsInline);
        fuzzyCompare(header.actionRow.x + header.actionRow.width, header.width, 0.5);
        // Where the cover and the title of a song row below stand.
        compare(header.artwork.mapToItem(header, 0, 0).x, 48);
        compare(titleX(), 94);

        header.title = "Long drive north, windows down, every song that still works at three in the morning";
        waitForItemPolished(header);
        verify(!header.actionsInline);
        verify(!header.titleText.truncated, "the whole title shows");
        compare(header.actionRow.x, titleX());
        verify(header.actionRow.y >= header.titleRow.y + header.titleRow.height);
        header.width = 1400;
        waitForItemPolished(header);
        verify(header.actionsInline && !header.titleText.truncated);

        // One long word cannot use the second line.
        header.title = "Sommernachtstraumkonzert";
        header.width = 670;
        waitForItemPolished(header);
        verify(!header.titleText.truncated);
    }

    Component {
        id: songListComponent
        Column {
            id: songList
            readonly property alias columns: columns
            readonly property alias header: header
            readonly property alias row: row
            width: 560

            MusicListColumns { id: columns; availableWidth: songList.width - 16 }
            MusicListHeader { id: header; width: parent.width; layout: columns }
            MusicListRow {
                id: row
                width: parent.width
                layout: columns
                song: ({
                    publicId: "song-1", title: "Song One", artistName: "Artist One", albumName: "Album One",
                    year: 2024, length: 200, available: true
                })
            }
        }
    }

    function test_music_list_columns_fit_narrow_widths_consistently() {
        const list = createTemporaryObject(songListComponent, testCase.Window.window.contentItem);
        waitForItemPolished(list);
        const ids = list.columns.shown.map(column => column.id);
        compare(ids, ["#", "title", "artist", "album", "year", "duration"]);
        const total = () => ids.reduce((sum, id) => sum + list.columns.fitted[id], 0);
        for (const id of ids) verify(list.columns.fitted[id] >= 40, "width below minimum for " + id);
        verify(total() <= list.width - 16 + 0.5, "columns overflow width: " + total());
        const heading = findChild(list.header, "musicListHeader-artist");
        const value = findByProperty(list.row, "text", "Artist One");
        verify(value.mapToItem(list, 0, 0).x >= heading.mapToItem(list, 0, 0).x);
        verify(value.mapToItem(list, value.width, 0).x <= heading.mapToItem(list, heading.width, 0).x + 0.5);

        list.width = 900;
        compare(total(), 764);
    }

    Component {
        id: menuComponent
        DesktopMenu {
            model: [
                { id: "delete", label: "Delete from library", icon: "trash", danger: true, enabled: false },
                { id: "danger", label: "Delete from library now", icon: "trash", danger: true },
                { id: "add", label: "Add to playlist", icon: "plus", submenu: [
                    { id: "p1", label: "A very long playlist name that must elide inside the submenu" },
                    { id: "p2", label: "Chill" }
                ] }
            ]
        }
    }

    function assertInsideWindow(popup) {
        const content = testCase.Window.window.contentItem;
        const parent = popup.parent && typeof popup.parent.mapToItem === "function" ? popup.parent : content;
        const point = parent.mapToItem(content, popup.x, popup.y);
        verify(point.x >= -0.5, "popup x " + point.x);
        verify(point.y >= -0.5, "popup y " + point.y);
        verify(point.x + popup.width <= content.width + 0.5,
               "popup right " + (point.x + popup.width) + " > " + content.width);
        verify(point.y + popup.height <= content.height + 0.5,
               "popup bottom " + (point.y + popup.height) + " > " + content.height);
    }

    function test_menu_and_submenu_stay_inside_the_window_at_corners() {
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem);
        verify(menu !== null);
        const content = testCase.Window.window.contentItem;
        let triggered = "";
        menu.triggered.connect(function(id) { triggered = id; });

        menu.showAt(content.width - 4, content.height - 4);
        wait(0);
        compare(menu.opened, true);
        assertInsideWindow(menu);

        menu.listView.currentIndex = 2;
        menu.openSubmenu(2);
        wait(0);
        compare(menu.submenuOpen, true);
        assertInsideWindow(menu);
        menu.triggerSubmenuIndex(0);
        wait(0);
        compare(triggered, "p1");
        compare(menu.opened, false);

        menu.showAt(4, 4);
        wait(0);
        assertInsideWindow(menu);
        menu.close();
    }

    Component {
        id: tooltipHostComponent
        Item {
            width: 320
            height: 200
        }
    }

    Component {
        id: tooltipTargetComponent
        Rectangle {
            x: 300
            y: 180
            width: 20
            height: 20
        }
    }

    Component {
        id: tooltipComponent
        DesktopTooltip {
            text: "A tooltip near the bottom-right edge"
            shown: true
        }
    }

    function test_tooltip_clamps_to_the_overlay_bounds() {
        const host = createTemporaryObject(tooltipHostComponent, testCase.Window.window.contentItem);
        DesktopTooltipLayer.host = host;
        const target = createTemporaryObject(tooltipTargetComponent, testCase.Window.window.contentItem);
        const tooltip = createTemporaryObject(tooltipComponent, testCase.Window.window.contentItem, {
            target: target
        });
        verify(tooltip !== null);
        wait(0);
        verify(tooltip.bubble.x >= 0);
        verify(tooltip.bubble.y >= 0);
        verify(tooltip.bubble.x + tooltip.bubble.width <= host.width + 0.5);
        verify(tooltip.bubble.y + tooltip.bubble.height <= host.height + 0.5);
        verify(tooltip.bubble.visible);
        DesktopTooltipLayer.host = null;
    }

    Component {
        id: textFitComponent
        DesktopText {
            width: 100
            text: "A long wrapped label that needs more than one line"
            fit: "wrap"
        }
    }

    function test_text_fit_modes_do_not_clip_unbounded_wrapped_text() {
        const label = createTemporaryObject(textFitComponent, testCase.Window.window.contentItem);
        verify(label !== null);
        wait(0);
        compare(label.wrapMode, Text.WordWrap);
        compare(label.elide, Text.ElideNone);
        verify(label.implicitHeight > DesktopTheme.text.body.size);
        verify(label.height + 0.5 >= label.implicitHeight);
        verify(!label.truncated);
        auditVisibleText(label);

        label.fit = "elide";
        wait(0);
        compare(label.wrapMode, Text.NoWrap);
        compare(label.elide, Text.ElideRight);
        verify(label.truncated);
    }

    function test_menu_danger_tone_mutes_when_disabled() {
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem);
        verify(menu !== null);
        menu.showAt(20, 20);
        tryVerify(function() { return menu.listView.itemAtIndex(1) !== null; });
        const disabledEntry = menu.listView.itemAtIndex(0);
        const enabledEntry = menu.listView.itemAtIndex(1);
        verify(disabledEntry !== null);
        verify(enabledEntry !== null);
        const disabledIcon = findByProperty(disabledEntry, "size", 16);
        verify(disabledIcon !== null);
        compare(disabledIcon.tone, "muted");
        verify(Qt.colorEqual(disabledIcon.color, DesktopTheme.color.mutedForeground));
        const enabledIcon = findByProperty(enabledEntry, "size", 16);
        verify(enabledIcon !== null);
        compare(enabledIcon.tone, "danger");
        // An opened menu highlights its first enabled entry.
        verify(enabledEntry.highlighted);
        verify(Qt.colorEqual(enabledIcon.color, DesktopTheme.color.stateDestructive));
        menu.listView.currentIndex = 2;
        tryCompare(enabledEntry, "highlighted", false);
        verify(Qt.colorEqual(enabledIcon.color, DesktopTheme.color.destructive));
        menu.close();
    }

    Component {
        id: alertsComponent
        Column {
            DesktopText { text: "Alert copy"; wrapMode: Text.WordWrap; elide: Text.ElideNone }
            DesktopBadge { text: "Unavailable"; variant: "danger" }
        }
    }

    function test_audit_helper_passes_representative_components() {
        const alerts = createTemporaryObject(alertsComponent, testCase.Window.window.contentItem);
        auditVisibleText(alerts);
    }

    Component {
        id: tabsComponent
        DesktopTabs {
            model: [
                { key: "music", label: "Music" },
                { key: "movies", label: "Movies" },
                { key: "tv", label: "TV" },
                { key: "podcasts", label: "Podcasts" },
                { key: "radio", label: "Radio" }
            ]
            currentKey: "music"
        }
    }

    function test_tabs_scroll_instead_of_clipping_in_narrow_widths() {
        const tabs = createTemporaryObject(tabsComponent, testCase.Window.window.contentItem, {
            width: 120
        });
        verify(tabs !== null);
        wait(0);
        verify(tabs.repeater.count === 5);
        const item = tabs.itemAt(4);
        verify(item !== null);
        const flick = tabs.children[0];
        verify(flick.contentWidth > flick.width);
        verify(flick.interactive === true);
    }

    Component {
        id: columnRowComponent
        MusicColumnSongRow {
            width: 180
            song: ({
                publicId: "song-1", title: "A long track title", artistName: "Artist", albumName: "Album",
                available: true, length: 200
            })
        }
    }

    function test_music_column_song_row_keeps_column_widths_nonnegative() {
        const row = createTemporaryObject(columnRowComponent, testCase.Window.window.contentItem);
        verify(row !== null);
        wait(0);
        verify(row.quarterWidth >= 0);
        verify(row.titleWidth >= 0);
        const innerWidth = row.width - 16;
        verify(40 + 64 + 2 * row.quarterWidth + row.titleWidth <= innerWidth + 0.5);

        row.width = 120;
        wait(0);
        verify(row.quarterWidth >= 0);
        verify(row.titleWidth >= 0);
        verify(40 + 64 + 2 * row.quarterWidth + row.titleWidth <= row.width - 16 + 0.5);
    }

    Component {
        id: adminClientComponent
        ScriptedClient {
            server: FakeServer { routes: ({ "/api/debug/spans": [] }) }
        }
    }

    Component {
        id: adminAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
        }
    }

    Component {
        id: spansHostComponent
        Item {
            property var client: null
            property var auth: null
            AdminSpansPage {
                anchors.fill: parent
                client: parent.client
                auth: parent.auth
            }
        }
    }

    function test_admin_spans_filters_wrap_at_minimum_content_width() {
        const client = createTemporaryObject(adminClientComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(spansHostComponent, testCase.Window.window.contentItem, {
            width: 752, height: 588, client: client, auth: auth
        });
        verify(host !== null);
        verify(waitForPolish(testCase.Window.window));
        const search = findByProperty(host, "objectName", "spansSearch");
        const service = findByProperty(host, "objectName", "spansService");
        const status = findByProperty(host, "objectName", "spansStatus");
        const minField = findByProperty(host, "objectName", "spansMinDuration");
        const maxField = findByProperty(host, "objectName", "spansMaxDuration");
        const sortField = findByProperty(host, "objectName", "spansSort");
        verify(search !== null && service !== null && status !== null);
        verify(minField !== null && maxField !== null && sortField !== null);
        const fields = [search, service, status, minField, maxField, sortField];
        for (let i = 0; i < fields.length; ++i) {
            const point = fields[i].mapToItem(host, 0, 0);
            verify(point.x >= 0, "filter x " + point.x);
            verify(point.x + fields[i].width <= host.width + 0.5,
                   "filter overflows right edge: " + fields[i].objectName + " "
                   + (point.x + fields[i].width) + " > " + host.width);
        }
        const searchPoint = search.mapToItem(host, 0, 0);
        const maxPoint = maxField.mapToItem(host, 0, 0);
        verify(maxPoint.y > searchPoint.y, "five filters must wrap onto a second line at 752 px");
    }

    Component {
        id: longDialogComponent
        DesktopDialog {
            width: 420
            title: "Long confirmation"
            confirmText: "Delete"
            cancelText: "Cancel"
            message: {
                let value = "";
                for (let i = 0; i < 80; ++i) {
                    value += "This confirmation message is long enough to overflow the minimum window "
                        + "if the dialog is not clamped and scrollable.\n";
                }
                return value;
            }
        }
    }

    function test_dialog_clamps_to_window_height_and_scrolls_body() {
        const dialog = createTemporaryObject(longDialogComponent, testCase.Window.window.contentItem);
        verify(dialog !== null);
        dialog.open();
        wait(0);
        const content = testCase.Window.window.contentItem;
        verify(dialog.opened);
        verify(dialog.y >= 0);
        verify(dialog.y + dialog.height <= content.height + 0.5);
        verify(dialog.bodyColumn.implicitHeight + dialog.topPadding + dialog.bottomPadding
               > dialog.height + 1, "long dialog body must be scrollable rather than clipped");
        dialog.close();
    }
}
