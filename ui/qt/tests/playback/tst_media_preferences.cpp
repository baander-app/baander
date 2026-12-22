#include "playback/media_preferences.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

QJsonObject audioTrack(const QString &key, int index, const QString &language,
                       int channels, bool isDefault, bool commentary = false)
{
    return QJsonObject{
        {u"key"_s, key}, {u"index"_s, index}, {u"language"_s, language},
        {u"title"_s, language.toUpper()}, {u"codec"_s, u"truehd"_s}, {u"channels"_s, channels},
        {u"isDefault"_s, isDefault}, {u"isCommentary"_s, commentary},
    };
}

QJsonObject subtitleTrack(const QString &key, int index, const QString &language,
                          bool sdh, bool isDefault = false)
{
    return QJsonObject{
        {u"key"_s, key}, {u"sourceKind"_s, u"embedded"_s}, {u"listingRevision"_s, u"rev-1"_s},
        {u"index"_s, index}, {u"language"_s, language}, {u"title"_s, language.toUpper()},
        {u"codec"_s, u"subrip"_s}, {u"isDefault"_s, isDefault}, {u"isForced"_s, false},
        {u"isSdh"_s, sdh}, {u"isText"_s, true},
    };
}

QJsonObject informationRoot()
{
    return QJsonObject{{u"data"_s, QJsonObject{
        {u"qualityChoices"_s, QJsonArray{
            QJsonObject{{u"id"_s, u"source"_s}, {u"label"_s, u"Source (1080p)"_s}, {u"width"_s, 1920}, {u"height"_s, 1080}},
            QJsonObject{{u"id"_s, u"720p"_s}, {u"label"_s, u"720p"_s}, {u"width"_s, 1280}, {u"height"_s, 720}},
        }},
        {u"audioTracks"_s, QJsonArray{
            audioTrack(u"a-commentary"_s, 4, u"eng"_s, 2, true, true),
            audioTrack(u"a-eng"_s, 1, u"eng"_s, 6, false),
            audioTrack(u"a-dan"_s, 2, u"dan"_s, 2, false),
        }},
        {u"subtitleTracks"_s, QJsonArray{
            subtitleTrack(u"s-eng"_s, 3, u"eng"_s, false, true),
        }},
        {u"chapters"_s, QJsonArray{QJsonObject{{u"start"_s, 0}, {u"end"_s, 10}, {u"title"_s, u"Intro"_s}}}},
        {u"preview"_s, QJsonObject{}},
    }}};
}

} // namespace

class MediaPreferencesTest : public QObject
{
    Q_OBJECT

private slots:
    void parsesPlaybackInformationTracksAndSelections()
    {
        const VideoPlaybackInformation information = parseVideoPlaybackInformation(informationRoot());
        QVERIFY(information.valid);
        QCOMPARE(information.qualityChoices.size(), 2);
        QCOMPARE(information.qualityChoices.at(0).id, u"source"_s);
        QCOMPARE(information.qualityChoices.at(0).label, u"Source (1080p)"_s);
        QCOMPARE(information.qualityChoices.at(0).width, 1920);
        QCOMPARE(information.qualityChoices.at(0).height, 1080);
        QCOMPARE(information.qualityChoices.at(1).id, u"720p"_s);
        QCOMPARE(information.qualityChoices.at(1).width, 1280);
        QCOMPARE(information.audioTracks.size(), 3);
        QCOMPARE(information.audioTracks.at(0).key, u"a-commentary"_s);
        QVERIFY(information.audioTracks.at(0).isDefault);
        QVERIFY(information.audioTracks.at(0).isCommentary);
        QCOMPARE(information.audioTracks.at(1).channels, 6);
        QCOMPARE(information.subtitleTracks.size(), 1);
        QCOMPARE(information.subtitleTracks.first().key, u"s-eng"_s);
        QVERIFY(information.subtitleTracks.first().isText);
        QCOMPARE(information.chapters.size(), 1);
        QVERIFY(!information.preview.has_value());

        const auto audio = parseAudioSelection(QJsonObject{{u"data"_s, QJsonObject{
            {u"version"_s, 4},
            {u"choice"_s, QJsonObject{{u"language"_s, u"eng"_s}, {u"channels"_s, 6}, {u"commentary"_s, false}}},
            {u"effectiveTrackKey"_s, u"a-eng"_s},
            {u"source"_s, u"series"_s},
        }}});
        QVERIFY(audio.has_value());
        QCOMPARE(audio->version, 4);
        QVERIFY(audio->choice.has_value());
        QCOMPARE(audio->choice->language, u"eng"_s);
        QCOMPARE(audio->effectiveTrackKey, u"a-eng"_s);
        QCOMPARE(audio->source, u"series"_s);

        const auto subtitles = parseSubtitleSelection(QJsonObject{{u"data"_s, QJsonObject{
            {u"version"_s, 2},
            {u"choice"_s, QJsonObject{
                {u"mode"_s, u"track"_s}, {u"language"_s, u"eng"_s}, {u"forced"_s, false},
                {u"sdh"_s, true}, {u"title"_s, u"English SDH"_s},
            }},
            {u"effectiveTrackKey"_s, QJsonValue::Null},
            {u"source"_s, u"series"_s},
        }}});
        QVERIFY(subtitles.has_value());
        QVERIFY(subtitles->choice.has_value());
        QVERIFY(subtitles->choice->sdh.value());
        QVERIFY(subtitles->effectiveTrackKey.isEmpty());
    }

    void parsesSidecarTrackFontKeysAndMissingIndex()
    {
        const QString key = QStringLiteral("x") + QString(32, QLatin1Char('a'));
        const QJsonObject root{{u"data"_s, QJsonObject{
            {u"audioTracks"_s, QJsonArray{}},
            {u"subtitleTracks"_s, QJsonArray{QJsonObject{
                {u"key"_s, key},
                {u"sourceKind"_s, u"sidecar"_s},
                {u"listingRevision"_s, u"listing-rev"_s},
                {u"fontKeys"_s, QJsonArray{u"f2"_s, u"f5"_s}},
                {u"index"_s, QJsonValue::Null},
                {u"language"_s, u"en"_s},
                {u"title"_s, u"English"_s},
                {u"codec"_s, u"ass"_s},
                {u"isDefault"_s, false},
                {u"isForced"_s, false},
                {u"isSdh"_s, true},
                {u"isText"_s, true},
            }}},
            {u"chapters"_s, QJsonArray{}},
            {u"preview"_s, QJsonObject{}},
        }}};
        const VideoPlaybackInformation information = parseVideoPlaybackInformation(root);
        QVERIFY(information.valid);
        QCOMPARE(information.subtitleTracks.size(), 1);
        const SubtitleTrackOption &track = information.subtitleTracks.first();
        QCOMPARE(track.key, key);
        QCOMPARE(track.sourceKind, u"sidecar"_s);
        QVERIFY(!track.index.has_value());
        QCOMPARE(track.fontKeys, QStringList({u"f2"_s, u"f5"_s}));
        QCOMPARE(track.language, u"en"_s);
        QVERIFY(track.isSdh);
        QCOMPARE(track.listingRevision, u"listing-rev"_s);
    }

    void timelinePreviewNeedsAReadySheetWithFrames()
    {
        const auto previewOf = [](const QJsonObject &preview) {
            QJsonObject root = informationRoot();
            QJsonObject data = root.value(u"data"_s).toObject();
            data.insert(u"preview"_s, preview);
            root.insert(u"data"_s, data);
            return parseVideoPlaybackInformation(root).preview;
        };
        QJsonObject sheet{
            {u"state"_s, u"ready"_s}, {u"url"_s, u"/api/videos/video-1/timeline-preview"_s},
            {u"interval"_s, 9.5}, {u"width"_s, 160}, {u"height"_s, 90},
            {u"columns"_s, 10}, {u"count"_s, 42},
        };
        const auto ready = previewOf(sheet);
        QVERIFY(ready.has_value());
        QCOMPARE(ready->interval, 9.5);
        QCOMPARE(ready->width, 160);
        QCOMPARE(ready->height, 90);
        QCOMPARE(ready->columns, 10);
        QCOMPARE(ready->count, 42);
        for (const QString &state : {u"pending"_s, u"failed"_s, u"unavailable"_s}) {
            sheet.insert(u"state"_s, state);
            QVERIFY(!previewOf(sheet).has_value());
        }
        sheet.insert(u"state"_s, u"ready"_s);
        sheet.insert(u"count"_s, 0);
        QVERIFY(!previewOf(sheet).has_value());
        sheet.insert(u"count"_s, 42);
        sheet.insert(u"interval"_s, 0);
        QVERIFY(!previewOf(sheet).has_value());
    }

    void effectiveTrackKeyAppliesSubstituteWithoutChangingRememberedChoice()
    {
        const VideoPlaybackInformation information = parseVideoPlaybackInformation(informationRoot());
        SubtitleSelection selection;
        selection.valid = true;
        selection.version = 4;
        selection.choice = SubtitleChoice{u"track"_s, u"eng"_s, false, true, u"English SDH"_s};
        selection.effectiveTrackKey = u"s-eng"_s;
        selection.source = u"series_substitute"_s;

        const auto track = resolveSubtitleTrack(information, selection);
        QVERIFY(track.has_value());
        QCOMPARE(track->key, u"s-eng"_s);
        QCOMPARE(track->index.value(), 3);
        QCOMPARE(selection.choice->language, u"eng"_s);
        QVERIFY(selection.choice->sdh.value());
        QCOMPARE(selection.source, u"series_substitute"_s);
    }

    void commentaryIsNotPickedUnlessChoiceAsks()
    {
        const VideoPlaybackInformation information = parseVideoPlaybackInformation(informationRoot());
        AudioSelection sourceDefault;
        sourceDefault.valid = true;
        sourceDefault.effectiveTrackKey.clear();
        const auto chosen = resolveAudioTrack(information, sourceDefault);
        QVERIFY(chosen.has_value());
        QCOMPARE(chosen->key, u"a-eng"_s);
        QVERIFY(!chosen->isCommentary);

        AudioSelection commentaryDefault;
        commentaryDefault.valid = true;
        commentaryDefault.effectiveTrackKey.clear();
        AudioChoice choice;
        choice.language = u"eng"_s;
        choice.channels = 2;
        choice.commentary = true;
        commentaryDefault.choice = choice;
        const auto withCommentary = resolveAudioTrack(information, commentaryDefault);
        QVERIFY(withCommentary.has_value());
        QVERIFY(withCommentary->isCommentary);
    }

    void parsesIntroSegmentsSuccessorAndSettings()
    {
        const QList<IntroSegment> segments = parseIntroSegments(QJsonObject{{u"data"_s, QJsonObject{
            {u"segments"_s, QJsonArray{
                QJsonObject{{u"episodePublicId"_s, u"ep-1"_s}, {u"type"_s, u"intro"_s}, {u"start"_s, 10}, {u"end"_s, 40}},
                QJsonObject{{u"episodePublicId"_s, u"ep-1"_s}, {u"type"_s, u"other"_s}, {u"start"_s, 50}, {u"end"_s, 60}},
            }},
        }}});
        QCOMPARE(segments.size(), 1);
        QCOMPARE(segments.first().start, 10.0);
        QCOMPARE(segments.first().end, 40.0);

        const auto successor = parseEpisodeSuccessor(QJsonObject{{u"data"_s, QJsonObject{
            {u"sourceEpisodeId"_s, u"ep-1"_s},
            {u"sourceVideoId"_s, u"video-1"_s},
            {u"fileHash"_s, u"abc"_s},
            {u"fileEndSourceEpisodeId"_s, u"ep-1"_s},
            {u"sourceDurationSeconds"_s, 120.0},
            {u"creditsStartSeconds"_s, QJsonValue::Null},
            {u"fileEndSuccessor"_s, QJsonValue::Null},
            {u"successorStartSeconds"_s, QJsonValue::Null},
            {u"successor"_s, QJsonObject{
                {u"titleKind"_s, u"episode"_s}, {u"titleId"_s, u"ep-2"_s}, {u"videoId"_s, u"video-2"_s},
                {u"title"_s, u"Episode 2"_s}, {u"seriesTitle"_s, u"Severance"_s},
                {u"seasonNumber"_s, 1}, {u"episodeNumber"_s, 2}, {u"positionSeconds"_s, 0},
                {u"posterUrl"_s, QJsonValue::Null}, {u"lastPlayedAt"_s, QJsonValue::Null},
                {u"expiresAt"_s, QJsonValue::Null},
            }},
        }}});
        QVERIFY(successor.has_value());
        QVERIFY(successor->valid);
        QVERIFY(!successor->creditsStartSeconds.has_value());
        QVERIFY(successor->successor.has_value());
        QCOMPARE(successor->successor->titleId, u"ep-2"_s);
        QCOMPARE(successor->successor->videoId, u"video-2"_s);

        const auto autoSkip = parseUserSettingBoolean(QJsonObject{{u"data"_s, QJsonArray{
            QJsonObject{{u"key"_s, u"video.auto_skip_intro"_s}, {u"value"_s, true}},
            QJsonObject{{u"key"_s, u"video.autoplay_next_episode"_s}, {u"value"_s, false}},
        }}}, u"video.auto_skip_intro"_s);
        QVERIFY(autoSkip.has_value());
        QVERIFY(*autoSkip);
    }
};

QTEST_GUILESS_MAIN(MediaPreferencesTest)
#include "tst_media_preferences.moc"
