import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "WatchTogether"
    when: windowShown
    width: 1728
    height: 972

    Facts { id: facts }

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

    function pressKey(key) {
        keyClick(key);
        wait(0);
    }

    function memberData(id, displayName, extra) {
        const data = {
            id: id,
            displayName: displayName,
            avatar: "",
            needsApproval: false,
            hasPin: false,
            isActive: false,
            lockedForSeconds: 0
        };
        if (extra) {
            for (const key in extra) data[key] = extra[key];
        }
        return data;
    }

    function sampleMovie() {
        return {
            publicId: "movie-arrival",
            title: "Arrival",
            year: 2016,
            runtime: 116,
            rating: 7.6,
            overview: "A linguist learns an alien language.",
            posterUrl: "",
            backdropUrl: "",
            genres: [{ slug: "sci-fi", name: "Science Fiction" }],
            videos: [{ publicId: "video-arrival", duration: 6960, positionSeconds: 0 }],
            defaultVideoPublicId: "video-arrival"
        };
    }

    function sampleSeries() {
        return {
            publicId: "series-severance",
            name: "Severance",
            overview: "Work-life balance, severed.",
            posterUrl: "",
            backdropUrl: "",
            unseasonedCount: 0,
            seasons: [
                { publicId: "season-1", number: 1, name: "Season 1", ownedCount: 1, totalCount: 1, watchedCount: 0 }
            ]
        };
    }

    function sampleEpisodes() {
        return [{
            publicId: "episode-s1e1",
            name: "Good News",
            stillUrl: "",
            seasonNumber: 1,
            episodeNumber: 1,
            seasonPublicId: "season-1",
            defaultVideoPublicId: "video-s1e1",
            watched: false,
            progress: null,
            videos: [{ publicId: "video-s1e1", duration: 3000, positionSeconds: 0 }]
        }];
    }

    Component {
        id: pickerComponent

        PickerScreen {
            width: 1920
            height: 1080
        }
    }

    Component {
        id: movieDetailComponent

        MovieDetailScreen {
            width: 1600
            height: 972
        }
    }

    Component {
        id: seriesDetailComponent

        SeriesDetailScreen {
            width: 1600
            height: 972
        }
    }

    Component {
        id: playerComponent

        PlayerScreen {
            width: 1600
            height: 900
        }
    }

    function test_watch_together_toggles_ask_pin_on_start_and_confirm_group() {
        const picked = [];
        const confirmed = [];
        const pinRequests = [];
        const pinSubmissions = [];
        const started = [];
        const picker = create(pickerComponent, {
            members: [
                memberData("member-a", "Alice"),
                memberData("member-b", "Ben", { hasPin: true }),
                memberData("member-c", "Casey")
            ],
            sendArbitrator: {
                noteMemberPicked: function(id) { picked.push(id); }
            }
        });
        verify(picker !== null);
        wait(0);
        picker.memberPickConfirmed.connect(function(id) { confirmed.push(id); });
        picker.pinPromptRequested.connect(function(id) { pinRequests.push(id); });
        picker.pinSubmitted.connect(function(id, pin) { pinSubmissions.push(id + ":" + pin); });
        picker.watchTogetherStarted.connect(function(ids, starter) {
            started.push({ ids: ids, starter: starter });
        });

        verify(picker.watchTogetherButton.visible);
        compare(picker.watchTogetherButton.text, "Watch together");
        picker.watchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        verify(picker.watchTogetherMode);
        compare(picker.headingText.text, "Watch together");
        verify(picker.startWatchTogetherButton.visible);
        verify(!picker.startWatchTogetherButton.enabled);
        verify(picker.watchTogetherHintLabel.visible);

        picker.focusMember(0);
        wait(0);
        pressKey(Qt.Key_Return);
        compare(picker.watchTogetherSelection.length, 1);
        compare(picker.watchTogetherStarterId, "member-a");
        const first = picker.memberRepeater.itemAt(0);
        verify(first.isSelected);
        verify(first.isStarter);
        verify(first.selectionMark.visible);
        compare(first.selectionMarkText.text, "Starter");
        verify(!picker.startWatchTogetherButton.enabled);

        picker.focusMember(1);
        wait(0);
        pressKey(Qt.Key_Return);
        compare(picker.watchTogetherSelection.length, 2);
        compare(picker.watchTogetherSelection[0], "member-a");
        compare(picker.watchTogetherSelection[1], "member-b");
        compare(picker.watchTogetherStarterId, "member-a");
        const second = picker.memberRepeater.itemAt(1);
        verify(second.isSelected);
        verify(!second.isStarter);
        compare(second.selectionMarkText.text, "Selected");
        verify(picker.startWatchTogetherButton.enabled);
        verify(picker.watchTogetherHintLabel.text.indexOf("Alice") >= 0);

        picker.startWatchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        verify(picker.pinPromptOpen);
        verify(picker.pinEntry.visible);
        compare(picker.pendingPinMemberId, "member-b");
        compare(pinRequests.length, 1);
        compare(pinRequests[0], "member-b");
        verify(picker.pinEntry.titleText.text.indexOf("Ben") >= 0);
        compare(started.length, 0);
        compare(activeFocusLeaves(picker), 1);

        picker.pinEntry.appendDigit("2");
        picker.pinEntry.appendDigit("4");
        picker.pinEntry.appendDigit("6");
        picker.pinEntry.appendDigit("8");
        picker.pinEntry.submit();
        wait(0);
        compare(pinSubmissions.length, 1);
        compare(pinSubmissions[0], "member-b:2468");
        compare(started.length, 0);
        picker.pinAccepted();
        wait(0);

        compare(started.length, 1);
        compare(started[0].ids.length, 2);
        compare(started[0].ids[0], "member-a");
        compare(started[0].ids[1], "member-b");
        compare(started[0].starter, "member-a");
        verify(!picker.watchTogetherMode);
        compare(picker.watchTogetherSelection.length, 0);
        compare(picker.watchTogetherStarterId, "");
        verify(picked.indexOf("member-b") >= 0);
        verify(confirmed.indexOf("member-b") >= 0);
        verify(confirmed.indexOf("member-a") >= 0);
    }

    function test_first_toggled_member_is_the_starter() {
        const picker = create(pickerComponent, {
            members: [
                memberData("member-a", "Alice"),
                memberData("member-b", "Ben")
            ]
        });
        verify(picker !== null);
        wait(0);
        picker.focusInitial();
        picker.watchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        picker.focusMember(1);
        wait(0);
        pressKey(Qt.Key_Return);
        compare(picker.watchTogetherStarterId, "member-b");
        picker.focusMember(0);
        wait(0);
        pressKey(Qt.Key_Return);
        compare(picker.watchTogetherSelection.length, 2);
        compare(picker.watchTogetherStarterId, "member-b");
        verify(picker.memberRepeater.itemAt(1).isStarter);
        verify(!picker.memberRepeater.itemAt(0).isStarter);
    }

    function test_back_in_watch_together_mode_leaves_with_no_group() {
        const picker = create(pickerComponent, {
            members: [
                memberData("member-a", "Alice"),
                memberData("member-b", "Ben")
            ]
        });
        verify(picker !== null);
        wait(0);
        let backs = 0;
        let cancelled = 0;
        let started = 0;
        picker.backRequested.connect(function() { backs += 1; });
        picker.watchTogetherCancelled.connect(function() { cancelled += 1; });
        picker.watchTogetherStarted.connect(function() { started += 1; });

        picker.watchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        picker.focusMember(0);
        pressKey(Qt.Key_Return);
        picker.focusMember(1);
        pressKey(Qt.Key_Return);
        compare(picker.watchTogetherSelection.length, 2);

        pressKey(Qt.Key_Escape);
        verify(!picker.watchTogetherMode);
        compare(picker.watchTogetherSelection.length, 0);
        compare(picker.watchTogetherStarterId, "");
        compare(backs, 0);
        compare(cancelled, 1);
        compare(started, 0);
        verify(picker.watchTogetherButton.visible);

        pressKey(Qt.Key_Escape);
        compare(backs, 1);
    }

    function test_cancelling_group_pin_keeps_mode_without_group() {
        const picker = create(pickerComponent, {
            members: [
                memberData("member-a", "Alice"),
                memberData("member-b", "Ben", { hasPin: true })
            ]
        });
        verify(picker !== null);
        wait(0);
        let cancelledPins = [];
        let started = 0;
        picker.pinCancelled.connect(function(id) { cancelledPins.push(id); });
        picker.watchTogetherStarted.connect(function() { started += 1; });

        picker.watchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        picker.focusMember(0);
        pressKey(Qt.Key_Return);
        picker.focusMember(1);
        pressKey(Qt.Key_Return);
        picker.startWatchTogetherButton.forceActiveFocus();
        wait(0);
        pressKey(Qt.Key_Return);
        verify(picker.pinPromptOpen);
        picker.pinEntry.cancel();
        wait(0);
        verify(!picker.pinPromptOpen);
        verify(picker.watchTogetherMode);
        compare(picker.watchTogetherSelection.length, 2);
        compare(cancelledPins.length, 1);
        compare(cancelledPins[0], "member-b");
        compare(started, 0);
    }

    function test_credit_warning_names_excluded_members_before_play() {
        const movie = create(movieDetailComponent, {
            movie: facts.movie(sampleMovie()),
            credits: [],
            creditExcludedMembers: [{ id: "member-b", displayName: "Ben" }]
        });
        verify(movie !== null);
        wait(0);
        verify(movie.creditWarningLabel.visible);
        verify(movie.creditWarningLabel.text.indexOf("Ben") >= 0);
        verify(movie.creditWarningLabel.text.indexOf("no credit") >= 0);

        const played = [];
        movie.playRequested.connect(function(videoId, start) { played.push(videoId + ":" + start); });
        movie.focusInitial();
        wait(0);
        pressKey(Qt.Key_Return);
        compare(played.length, 1);
        compare(played[0], "video-arrival:0");

        const series = create(seriesDetailComponent, {
            series: facts.series(sampleSeries(), sampleEpisodes()),
            episodes: sampleEpisodes().map(episode => facts.episode(episode)),
            credits: [],
            creditExcludedMembers: [
                { id: "member-b", displayName: "Ben" },
                { id: "member-c", displayName: "Cara" }
            ]
        });
        verify(series !== null);
        wait(0);
        verify(series.creditWarningLabel.visible);
        verify(series.creditWarningLabel.text.indexOf("Ben and Cara") >= 0);
        verify(series.creditWarningLabel.text.indexOf("no credit") >= 0);

        const player = create(playerComponent, {
            controlsShown: true,
            title: "Arrival",
            creditWarning: "Ben cannot see this title in their library and will get no credit."
        });
        verify(player !== null);
        wait(0);
        verify(player.creditWarningLabel.visible);
        verify(player.creditWarningLabel.text.indexOf("Ben") >= 0);
    }
}
