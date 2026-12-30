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

    Component {
        id: spyComponent
        SignalSpy {}
    }

    function openPicker(picked) {
        const picker = create(pickerComponent, {
            members: [memberData("member-a", "Alice"), memberData("member-b", "Ben", { hasPin: true }), memberData("member-c", "Casey")],
            sendArbitrator: { noteMemberPicked: function(id) { picked.push(id); } }
        });
        picker.open();
        verify(picker.watchTogetherButton.visible);
        picker.watchTogetherButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(picker.watchTogetherMode);
        return picker;
    }

    function choose(picker, index) {
        picker.focusMember(index);
        pressKey(Qt.Key_Return);
    }

    function test_a_group_starts_after_the_pins_of_its_members() {
        const picked = [];
        const picker = openPicker(picked);
        const started = createTemporaryObject(spyComponent, testCase, { target: picker, signalName: "watchTogetherStarted" });
        const submitted = createTemporaryObject(spyComponent, testCase, { target: picker, signalName: "pinSubmitted" });
        compare(picker.headingText.text, "Who watches together?");
        verify(picker.memberRepeater.itemAt(0).activeFocus);
        verify(!picker.startWatchTogetherButton.enabled);
        compare(picker.watchTogetherHintLabel.text, "Choose at least two. Progress is saved for each of them.");

        choose(picker, 1);
        compare(picker.memberRepeater.itemAt(1).note, "Watches");
        verify(!picker.startWatchTogetherButton.enabled);
        choose(picker, 0);
        verify(picker.startWatchTogetherButton.enabled);
        compare(picker.watchTogetherHintLabel.text, "The TV shows the pages of Ben. Progress is saved for everybody.");

        picker.startWatchTogetherButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(picker.pinEntry.titleText.text, "PIN of Ben");
        compare(started.count, 0);
        for (const digit of "2468") keyClick(digit);
        pressKey(Qt.Key_Return);
        compare(submitted.signalArguments[0][0] + ":" + submitted.signalArguments[0][1], "member-b:2468");
        picker.pinAccepted();

        compare(started.count, 1);
        compare(started.signalArguments[0][0], ["member-b", "member-a"]);
        compare(started.signalArguments[0][1], "member-b", "the first one who was chosen");
        verify(!picker.watchTogetherMode);
        compare(picked.sort(), ["member-a", "member-b"]);
    }

    function test_a_member_is_taken_out_of_the_choice_again() {
        const picker = openPicker([]);
        choose(picker, 0);
        choose(picker, 2);
        compare(picker.watchTogetherStarterId, "member-a");
        choose(picker, 0);
        compare(picker.watchTogetherSelection, ["member-c"]);
        compare(picker.watchTogetherStarterId, "member-c");
        verify(!picker.memberRepeater.itemAt(0).chosen);
    }

    function test_back_leaves_the_choice_without_a_group() {
        const picker = openPicker([]);
        const back = createTemporaryObject(spyComponent, testCase, { target: picker, signalName: "backRequested" });
        picker.activeMemberId = "member-a";
        choose(picker, 0);
        pressKey(Qt.Key_Escape);
        verify(!picker.watchTogetherMode);
        compare(picker.watchTogetherSelection, []);
        verify(picker.watchTogetherButton.activeFocus);
        compare(back.count, 0);
        pressKey(Qt.Key_Escape);
        compare(back.count, 1);
    }

    function test_back_from_a_pin_leads_to_the_choice() {
        const picker = openPicker([]);
        const started = createTemporaryObject(spyComponent, testCase, { target: picker, signalName: "watchTogetherStarted" });
        choose(picker, 0);
        choose(picker, 1);
        picker.startWatchTogetherButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        verify(picker.pinPromptOpen);
        pressKey(Qt.Key_Escape);
        verify(!picker.pinPromptOpen);
        verify(picker.watchTogetherMode);
        compare(picker.watchTogetherSelection.length, 2);
        verify(picker.startWatchTogetherButton.activeFocus);
        compare(started.count, 0);
    }

    function test_a_group_that_watches_can_be_ended() {
        const picker = create(pickerComponent, { members: [memberData("member-a", "Alice"), memberData("member-c", "Casey")], watchingTogether: true });
        const ended = createTemporaryObject(spyComponent, testCase, { target: picker, signalName: "watchTogetherEnded" });
        picker.open();
        verify(!picker.watchTogetherButton.visible);
        picker.endWatchTogetherButton.forceActiveFocus();
        pressKey(Qt.Key_Return);
        compare(ended.count, 1);
        picker.watchingTogether = false;
        tryVerify(() => picker.watchTogetherButton.visible);
        tryVerify(() => activeFocusLeaves(picker) === 1);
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
