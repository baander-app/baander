import QtQuick
import QtTest
import Baander.Components
import Baander.Screens

TestCase {
    id: testCase
    name: "TvPrompt"
    when: windowShown
    width: 1920
    height: 1080

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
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

    Component {
        id: questionComponent

        Item {
            id: page
            width: 1920
            height: 1080
            property alias behind: behind
            property alias prompt: prompt

            FocusButton {
                id: behind
                x: 100
                y: 100
                text: "Behind"
            }

            Prompt {
                id: prompt
                title: "Sign Grethe out of this TV?"
                message: "To use it again, Grethe signs in with a phone."
                acceptText: "Sign out"
            }
        }
    }

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function openQuestion(properties) {
        const page = create(questionComponent);
        for (const name in properties || {}) page.prompt[name] = properties[name];
        page.behind.forceActiveFocus();
        page.prompt.open = true;
        waitForRendering(page);
        return page;
    }

    function spy(item, name) {
        return createTemporaryObject(spyComponent, testCase, { target: item, signalName: name });
    }

    function test_a_question_begins_with_the_answer_that_changes_nothing() {
        const page = openQuestion(), prompt = page.prompt;
        const accepted = spy(prompt, "accepted"), declined = spy(prompt, "declined");
        verify(prompt.declineButton.activeFocus);
        compare(prompt.declineButton.text, "Not now");
        compare(visibleFocusRings(page), 1);
        pressKey(Qt.Key_Down);
        pressKey(Qt.Key_Left);
        verify(prompt.declineButton.activeFocus, "the page below gets no arrow");
        pressKey(Qt.Key_Right);
        verify(prompt.acceptButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare([accepted.count, declined.count, prompt.open], [1, 0, false]);
        verify(page.behind.activeFocus);

        prompt.open = true;
        pressKey(Qt.Key_Escape);
        compare([accepted.count, declined.count, prompt.open], [1, 1, false]);
        verify(page.behind.activeFocus);
    }

    function test_a_mouse_answers_and_a_click_beside_the_question_declines() {
        const page = openQuestion(), prompt = page.prompt;
        const accepted = spy(prompt, "accepted"), declined = spy(prompt, "declined");
        mouseClick(prompt, 960, prompt.titleText.mapToItem(prompt, 0, 0).y);
        verify(prompt.open, "a click on the question itself");
        mouseClick(prompt.acceptButton);
        compare([accepted.count, declined.count], [1, 0]);
        prompt.open = true;
        mouseClick(prompt, 20, 20);
        compare([accepted.count, declined.count, prompt.open], [1, 1, false]);
    }

    function test_long_texts_leave_the_buttons_on_the_screen() {
        const page = openQuestion({ title: "Sign Alexandrine Charlotte Tordenskjoldsgaardsen out? ".repeat(6), message: "The encoder failed. ".repeat(200) });
        const button = page.prompt.acceptButton;
        verify(button.mapToItem(page, 0, button.height).y < page.height - 54);
    }

    Component {
        id: promptFixtureComponent

        Item {
            id: fixture
            width: 1920
            height: 1080
            property alias behind: behind
            property alias overlay: overlay
            property int behindActivations: 0
            property int acceptedCount: 0
            property int declinedCount: 0

            FocusButton {
                id: behind
                objectName: "behindButton"
                x: 100
                y: 100
                text: "Behind"
                onActivated: fixture.behindActivations += 1
            }

            Item {
                id: videoSurface
                objectName: "simulatedVideoSurface"
                anchors.fill: parent
                visible: true
            }

            TvPromptOverlay {
                id: overlay
                anchors.fill: parent
                onAccepted: fixture.acceptedCount += 1
                onDeclined: fixture.declinedCount += 1
            }
        }
    }

    Component {
        id: pickerPromptFixtureComponent

        Item {
            id: pickerFixture
            width: 1920
            height: 1080
            property alias picker: picker
            property alias overlay: overlay
            property int chosenCount: 0
            property int declinedCount: 0

            PickerScreen {
                id: picker
                anchors.fill: parent
                members: [{
                    id: "member-a",
                    displayName: "Alice",
                    avatar: "gradient-violet",
                    needsApproval: false,
                    hasPin: false,
                    isActive: true,
                    lockedForSeconds: 0
                }]
                onMemberChosen: pickerFixture.chosenCount += 1
            }

            TvPromptOverlay {
                id: overlay
                anchors.fill: parent
                senderName: "Ben"
                onDeclined: pickerFixture.declinedCount += 1
            }
        }
    }

    Component {
        id: failureFixtureComponent

        Item {
            id: failureFixture
            width: 1920
            height: 1080
            property alias behind: behind
            property alias failure: failure
            property int resumeRequests: 0
            property int dismissals: 0

            FocusButton {
                id: behind
                objectName: "failureBehind"
                x: 100
                y: 100
                text: "Behind"
            }

            TvSendFailureOverlay {
                id: failure
                anchors.fill: parent
                onResumeRequested: failureFixture.resumeRequests += 1
                onDismissed: failureFixture.dismissals += 1
            }
        }
    }

    function test_prompt_names_sender_shows_countdown_defaults_to_decline_and_answers_ok_and_back() {
        const fixture = create(promptFixtureComponent);
        verify(fixture !== null);
        fixture.behind.forceActiveFocus();
        wait(0);

        fixture.overlay.senderName = "Ben";
        fixture.overlay.remainingSeconds = 30;
        fixture.overlay.promptOpen = true;
        wait(0);

        verify(fixture.overlay.visible);
        verify(fixture.overlay.z > fixture.behind.z);
        verify(fixture.overlay.prompt.visible);
        verify(fixture.overlay.prompt.title.indexOf("Ben") >= 0);
        verify(fixture.overlay.prompt.message.indexOf("Ben") >= 0);
        verify(fixture.overlay.prompt.declineButton.activeFocus);
        verify(fixture.overlay.prompt.messageText.text.endsWith("Without an answer it is declined in 30 s."));
        compare(fixture.overlay.prompt.acceptText, "Play");
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        // OK on the default Decline answers the prompt and does not reach the screen behind.
        pressKey(Qt.Key_Return);
        compare(fixture.declinedCount, 1);
        compare(fixture.acceptedCount, 0);
        compare(fixture.behindActivations, 0);
        verify(!fixture.overlay.prompt.open);
        fixture.overlay.promptOpen = false;
        wait(0);
        verify(fixture.behind.activeFocus);

        fixture.overlay.promptOpen = true;
        wait(0);
        verify(fixture.overlay.prompt.declineButton.activeFocus);
        pressKey(Qt.Key_Right);
        verify(fixture.overlay.prompt.acceptButton.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);
        pressKey(Qt.Key_Return);
        compare(fixture.acceptedCount, 1);
        verify(!fixture.overlay.prompt.open);
        fixture.overlay.promptOpen = false;
        wait(0);

        fixture.overlay.promptOpen = true;
        wait(0);
        verify(fixture.overlay.prompt.declineButton.activeFocus);
        pressKey(Qt.Key_Back);
        compare(fixture.declinedCount, 2);
        verify(!fixture.overlay.prompt.open);
    }

    function test_prompt_countdown_follows_the_model_and_overlays_video_playback() {
        const fixture = create(promptFixtureComponent);
        verify(fixture !== null);
        fixture.overlay.senderName = "Ben";
        fixture.overlay.remainingSeconds = 30;
        fixture.overlay.promptOpen = true;
        wait(0);

        fixture.overlay.remainingSeconds = 12;
        wait(0);
        verify(fixture.overlay.prompt.messageText.text.endsWith("Without an answer it is declined in 12 s."));
        verify(fixture.overlay.prompt.visible);
        verify(fixture.overlay.prompt.declineButton.activeFocus);
        const children = fixture.children;
        for (let i = 0; i < children.length; ++i) {
            if (children[i].objectName === "simulatedVideoSurface") {
                verify(fixture.overlay.z > children[i].z);
            }
        }
        pressKey(Qt.Key_Right);
        pressKey(Qt.Key_Return);
        compare(fixture.acceptedCount, 1);
    }

    function test_prompt_shows_above_the_open_picker_and_answers_before_it() {
        const fixture = create(pickerPromptFixtureComponent);
        verify(fixture !== null);
        fixture.picker.focusInitial();
        wait(0);
        verify(fixture.picker.memberRepeater.itemAt(0).activeFocus);

        fixture.overlay.promptOpen = true;
        wait(0);
        verify(fixture.overlay.visible);
        verify(fixture.overlay.z > fixture.picker.z);
        verify(fixture.overlay.prompt.declineButton.activeFocus);
        compare(activeFocusLeaves(fixture), 1);

        pressKey(Qt.Key_Return);
        compare(fixture.declinedCount, 1);
        compare(fixture.chosenCount, 0);
        verify(!fixture.overlay.prompt.open);
        fixture.overlay.promptOpen = false;
        wait(0);
        verify(fixture.picker.memberRepeater.itemAt(0).activeFocus);
        pressKey(Qt.Key_Return);
        compare(fixture.chosenCount, 1);
    }

    function test_a_send_that_does_not_play_offers_the_way_back() {
        const fixture = create(failureFixtureComponent), failure = fixture.failure;
        fixture.behind.forceActiveFocus();
        failure.senderName = "Signe";
        failure.message = "Signe's send could not be played (audio_codec_unsupported).";
        failure.resumeText = "Resume Grethe's movie";
        failure.previousMemberName = "Grethe";
        failure.previousPosition = 754;
        failure.failureOpen = true;
        const prompt = failure.prompt;
        compare(prompt.titleText.text, "What Signe sent does not play");
        compare(prompt.messageText.text, "Signe's send could not be played (audio_codec_unsupported). Grethe was at 12:34.");
        compare([failure.clock(42.5), failure.clock(3723)], ["0:42", "1:02:03"]);
        verify(prompt.declineButton.activeFocus);
        compare(prompt.declineButton.text, "Close");
        pressKey(Qt.Key_Right);
        compare(prompt.acceptButton.text, "Resume Grethe's movie");
        pressKey(Qt.Key_Return);
        compare(fixture.resumeRequests, 1);
        failure.failureOpen = false;
        verify(fixture.behind.activeFocus);

        failure.failureOpen = true;
        pressKey(Qt.Key_Escape);
        compare(fixture.dismissals, 1);
    }

    function test_nothing_to_go_back_to_leaves_only_close() {
        const fixture = create(failureFixtureComponent), prompt = fixture.failure.prompt;
        fixture.failure.message = "Signe's send could not be played.";
        fixture.failure.failureOpen = true;
        verify(!prompt.acceptButton.visible);
        compare(prompt.messageText.text, "Signe's send could not be played.");
        pressKey(Qt.Key_Right);
        verify(prompt.declineButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare([fixture.dismissals, fixture.resumeRequests], [1, 0]);
    }
}
