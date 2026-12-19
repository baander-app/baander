import QtQuick
import QtTest
import Baander.Theme
import Baander.Components

TestCase {
    id: testCase
    name: "PanelAndShell"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    Component {
        id: panelFixtureComponent

        FocusScope {
            id: fixture
            width: 1200
            height: 800
            property alias trigger: trigger
            property alias panel: panel
            property int chosenIndex: -1
            property var chosenValue: null
            property int closeCount: 0

            FocusButton {
                id: trigger
                objectName: "panelTrigger"
                x: 100
                y: 100
                text: "Members"
                onActivated: {
                    if (fixture.panel.open) fixture.panel.close();
                    else fixture.panel.open = true;
                }
            }

            Panel {
                id: panel
                x: 100
                y: 220
                title: "Choose a member"
                model: ["Alex", "Ben", "Casey"]
                onChosen: function(index, value) {
                    fixture.chosenIndex = index;
                    fixture.chosenValue = value;
                }
                onClosed: fixture.closeCount += 1
            }

            Keys.onRightPressed: function(event) {
                if (fixture.panel.open) {
                    fixture.panel.focusFirst();
                    event.accepted = true;
                }
            }
        }
    }

    Component {
        id: shellComponent

        AppShell {
            id: shell
            width: 1920
            height: 1080
            property int chosenIndex: -1
            property var chosenMember: null
            property string lastRailEntry: ""
            property int railActivatedCount: 0
            property int panelClosedCount: 0

            onMemberChosen: function(index, member) {
                chosenIndex = index;
                chosenMember = member;
            }
            onRailEntryActivated: function(id) {
                lastRailEntry = id;
                railActivatedCount += 1;
            }
            onMemberPanelClosed: panelClosedCount += 1
        }
    }

    Component {
        id: promptFixtureComponent

        Item {
            id: fixture
            width: 1200
            height: 800
            property alias behind: behind
            property alias prompt: prompt
            property int acceptedCount: 0
            property int declinedCount: 0
            property int timedOutCount: 0
            property int promptClosedCount: 0

            FocusButton {
                id: behind
                x: 40
                y: 40
                text: "Behind"
            }

            Prompt {
                id: prompt
                width: fixture.width
                height: fixture.height
                title: "Play from Ben?"
                message: "Ben sent a movie to this TV."
                onAccepted: fixture.acceptedCount += 1
                onDeclined: fixture.declinedCount += 1
                onTimedOut: fixture.timedOutCount += 1
                onClosed: fixture.promptClosedCount += 1
            }
        }
    }

    function activeFocusLeaves(item) {
        let count = 0;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += activeFocusLeaves(children[i]);
        if (item.activeFocus === true && count === 0) count = 1;
        return count;
    }

    function visibleFocusRings(item) {
        let count = 0;
        if (item.focusRing !== undefined && item.focusRing !== null && item.focusRing.visible === true) count += 1;
        const children = item.children || [];
        for (let i = 0; i < children.length; ++i) count += visibleFocusRings(children[i]);
        return count;
    }

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function test_panel_toggles_closed_on_second_button_press() {
        const fixture = create(panelFixtureComponent);
        verify(fixture !== null);
        fixture.trigger.forceActiveFocus();
        wait(0);

        pressKey(Qt.Key_Return);
        verify(fixture.panel.open);
        verify(fixture.panel.visible);
        compare(fixture.panel.optionRepeater.count, 3);
        compare(fixture.chosenIndex, -1);
        compare(fixture.trigger.activeFocus, true);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Return);
        verify(!fixture.panel.open);
        compare(fixture.chosenIndex, -1);
        compare(fixture.closeCount, 1);
        compare(fixture.trigger.activeFocus, true);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
    }

    function test_panel_chooses_option_and_restores_button_focus() {
        const fixture = create(panelFixtureComponent);
        verify(fixture !== null);
        fixture.trigger.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        verify(fixture.panel.open);

        pressKey(Qt.Key_Right);
        verify(fixture.panel.activeFocus);
        verify(fixture.panel.optionRepeater.itemAt(0).activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Down);
        verify(fixture.panel.optionRepeater.itemAt(1).activeFocus);
        compare(fixture.panel.activeIndex, 1);

        pressKey(Qt.Key_Return);
        verify(!fixture.panel.open);
        compare(fixture.chosenIndex, 1);
        compare(fixture.chosenValue, "Ben");
        compare(fixture.closeCount, 1);
        compare(fixture.trigger.activeFocus, true);
        compare(fixture.panel.visible, false);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
    }

    function test_panel_closes_on_back_from_an_option() {
        const fixture = create(panelFixtureComponent);
        verify(fixture !== null);
        fixture.trigger.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        pressKey(Qt.Key_Right);
        verify(fixture.panel.optionRepeater.itemAt(0).activeFocus);

        pressKey(Qt.Key_Escape);

        verify(!fixture.panel.open);
        compare(fixture.chosenIndex, -1);
        compare(fixture.closeCount, 1);
        compare(fixture.trigger.activeFocus, true);
    }

    function test_shell_keeps_content_inside_safe_area() {
        const shell = create(shellComponent);
        verify(shell !== null);
        wait(0);
        verify(shell.rail.itemForEntry("music").activeFocus);

        compare(shell.contentArea.x, Theme.safeArea.horizontal);
        compare(shell.contentArea.y, Theme.safeArea.vertical);
        compare(shell.contentArea.width, 1920 - 2 * Theme.safeArea.horizontal);
        compare(shell.contentArea.height, 1080 - 2 * Theme.safeArea.vertical);
        compare(shell.rail.x, shell.contentArea.x);
        compare(shell.rail.y, shell.contentArea.y);
        const stackPos = shell.navigationStack.mapToItem(shell, 0, 0);
        verify(stackPos.x >= shell.contentArea.x + shell.rail.width);
        verify(stackPos.y >= shell.contentArea.y);
        compare(shell.rail.visibleCount, 6);
        compare(shell.rail.itemForEntry("nowPlaying").visible, false);

        const labels = [];
        const entries = shell.rail.visibleEntries();
        for (let i = 0; i < entries.length; ++i) labels.push(entries[i].label);
        compare(labels.join("|"), "Music|Movies|TV|Search|Who's listening|Box settings");
    }

    function test_shell_shows_now_playing_entry_while_music_plays() {
        const shell = create(shellComponent);
        verify(shell !== null);
        wait(0);
        shell.focusInitial();
        wait(0);
        verify(shell.rail.itemForEntry("music").activeFocus);

        shell.musicPlaying = true;
        wait(0);

        compare(shell.rail.visibleCount, 7);
        verify(shell.rail.itemForEntry("nowPlaying").visible);
        verify(shell.rail.itemForEntry("music").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);

        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Down);
        verify(shell.rail.itemForEntry("nowPlaying").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);

        shell.musicPlaying = false;
        wait(0);

        compare(shell.rail.visibleCount, 6);
        verify(!shell.rail.itemForEntry("nowPlaying").visible);
        verify(shell.rail.itemForEntry("music").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);
    }

    function test_shell_rail_activation_and_member_panel_toggle() {
        const shell = create(shellComponent, {
            members: [{ name: "Alex" }, { name: "Ben" }]
        });
        verify(shell !== null);
        wait(0);
        shell.focusInitial();
        wait(0);

        pressKey(Qt.Key_Down);
        verify(shell.rail.itemForEntry("movies").activeFocus);
        pressKey(Qt.Key_Return);
        compare(shell.activeRailEntry, "movies");
        compare(shell.lastRailEntry, "movies");
        compare(shell.railActivatedCount, 1);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);

        verify(shell.rail.focusEntry("who"));
        wait(0);
        verify(shell.rail.itemForEntry("who").activeFocus);
        pressKey(Qt.Key_Return);
        verify(shell.memberPanel.open);
        verify(shell.rail.itemForEntry("who").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);

        pressKey(Qt.Key_Return);
        verify(!shell.memberPanel.open);
        compare(shell.panelClosedCount, 1);
        compare(shell.chosenIndex, -1);
        verify(shell.rail.itemForEntry("who").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);
    }

    function test_shell_member_panel_chooses_member_and_returns_focus() {
        const shell = create(shellComponent, {
            members: [{ name: "Alex" }, { name: "Ben" }]
        });
        verify(shell !== null);
        wait(0);
        shell.focusInitial();
        wait(0);
        verify(shell.rail.focusEntry("who"));
        wait(0);
        pressKey(Qt.Key_Return);
        verify(shell.memberPanel.open);

        pressKey(Qt.Key_Right);
        verify(shell.memberPanel.activeFocus);
        verify(shell.memberPanel.optionRepeater.itemAt(0).activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);

        pressKey(Qt.Key_Down);
        verify(shell.memberPanel.optionRepeater.itemAt(1).activeFocus);
        pressKey(Qt.Key_Return);

        verify(!shell.memberPanel.open);
        compare(shell.chosenIndex, 1);
        compare(shell.chosenMember.name, "Ben");
        verify(shell.rail.itemForEntry("who").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);
    }

    function test_shell_back_closes_open_panel_before_other_handling() {
        const shell = create(shellComponent, {
            members: [{ name: "Alex" }]
        });
        verify(shell !== null);
        wait(0);
        shell.focusInitial();
        wait(0);
        verify(shell.rail.focusEntry("who"));
        wait(0);
        pressKey(Qt.Key_Return);
        verify(shell.memberPanel.open);

        pressKey(Qt.Key_Escape);

        verify(!shell.memberPanel.open);
        compare(shell.panelClosedCount, 1);
        verify(shell.rail.itemForEntry("who").activeFocus);
        compare(activeFocusLeaves(shell), 1);
        compare(visibleFocusRings(shell), 1);
    }

    function test_prompt_defaults_to_decline_and_restores_focus() {
        const fixture = create(promptFixtureComponent);
        verify(fixture !== null);
        fixture.behind.forceActiveFocus();
        wait(0);

        fixture.prompt.open = true;
        wait(0);

        verify(fixture.prompt.open);
        verify(fixture.prompt.declineButton.activeFocus);
        verify(fixture.prompt.countdownLabel.visible);
        compare(fixture.prompt.countdownLabel.text, "30 s");
        compare(fixture.prompt.countdownText, "30 s");
        compare(fixture.prompt.remainingSeconds, 30);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Right);
        verify(fixture.prompt.acceptButton.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Return);

        verify(!fixture.prompt.open);
        compare(fixture.acceptedCount, 1);
        verify(fixture.behind.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        fixture.prompt.open = true;
        wait(0);
        verify(fixture.prompt.declineButton.activeFocus);
        pressKey(Qt.Key_Return);

        verify(!fixture.prompt.open);
        compare(fixture.declinedCount, 1);
        verify(fixture.behind.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
    }

    function test_prompt_times_out_and_restores_focus() {
        const fixture = create(promptFixtureComponent);
        verify(fixture !== null);
        fixture.behind.forceActiveFocus();
        wait(0);
        fixture.prompt.timeoutSeconds = 1;
        fixture.prompt.open = true;
        wait(0);
        compare(fixture.prompt.countdownLabel.text, "1 s");

        wait(1200);

        verify(!fixture.prompt.open);
        compare(fixture.timedOutCount, 1);
        verify(fixture.behind.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
    }
}
