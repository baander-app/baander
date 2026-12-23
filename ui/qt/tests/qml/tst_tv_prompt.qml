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
        verify(fixture.overlay.prompt.countdownLabel.visible);
        compare(fixture.overlay.prompt.countdownLabel.text, "30 s");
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
        compare(fixture.overlay.prompt.countdownLabel.text, "12 s");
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

    function test_failure_overlay_shows_the_failure_and_offers_previous_resume() {
        const fixture = create(failureFixtureComponent);
        verify(fixture !== null);
        fixture.behind.forceActiveFocus();
        wait(0);

        fixture.failure.senderName = "Ben";
        fixture.failure.message = "Ben's send could not be played (audio_codec_unsupported).";
        fixture.failure.resumeText = "Resume Alice's movie";
        fixture.failure.previousMemberName = "Alice";
        fixture.failure.previousPosition = 42.5;
        fixture.failure.failureOpen = true;
        wait(0);

        verify(fixture.failure.visible);
        verify(fixture.failure.titleText.text.indexOf("Ben") >= 0);
        verify(fixture.failure.messageText.text.indexOf("audio_codec_unsupported") >= 0);
        verify(fixture.failure.resumeDetailText.text.indexOf("Alice") >= 0);
        verify(fixture.failure.resumeDetailText.text.indexOf("00:42") >= 0);
        verify(fixture.failure.resumeButton.text.indexOf("Alice") >= 0);
        verify(fixture.failure.resumeButton.activeFocus);
        compare(activeFocusLeaves(fixture), 1);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Return);
        compare(fixture.resumeRequests, 1);
        fixture.failure.failureOpen = false;
        wait(0);
        verify(fixture.behind.activeFocus);

        fixture.failure.failureOpen = true;
        wait(0);
        pressKey(Qt.Key_Escape);
        compare(fixture.dismissals, 1);
    }

    function test_failure_overlay_offers_no_resume_when_nothing_played_before() {
        const fixture = create(failureFixtureComponent);
        fixture.failure.message = "Ben's send could not be played.";
        fixture.failure.failureOpen = true;
        verify(!fixture.failure.resumeButton.visible);
        verify(fixture.failure.dismissButton.activeFocus);
        compare(visibleFocusRings(fixture), 1);

        pressKey(Qt.Key_Right);
        verify(fixture.failure.dismissButton.activeFocus);
        pressKey(Qt.Key_Return);
        compare(fixture.dismissals, 1);
        compare(fixture.resumeRequests, 0);
    }
}
