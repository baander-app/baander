#include "playback/media_preferences.h"

#include "core/bridge/convert.h"

#include "baander/client/media/episode_flow.h"
#include "baander/client/media/playback_information.h"

#include <algorithm>

namespace baander::playback {

namespace {

QualityChoiceOption qualityToQt(const client::QualityChoice &choice)
{
    return {.id = core::toQt(choice.id), .label = core::toQt(choice.label), .width = choice.width, .height = choice.height};
}

AudioTrackOption audioToQt(const client::AudioTrack &track)
{
    return {
        .key = core::toQt(track.key),
        .index = track.index,
        .language = core::toQt(track.language),
        .title = core::toQt(track.title),
        .codec = core::toQt(track.codec),
        .channels = track.channels,
        .isDefault = track.isDefault,
        .isCommentary = track.isCommentary,
    };
}

client::AudioTrack trackToCore(const AudioTrackOption &track)
{
    return {
        .key = core::toCore(track.key),
        .index = track.index,
        .language = core::toCore(track.language),
        .title = core::toCore(track.title),
        .codec = core::toCore(track.codec),
        .channels = track.channels,
        .isDefault = track.isDefault,
        .isCommentary = track.isCommentary,
    };
}

SubtitleTrackOption subtitleToQt(const client::SubtitleTrack &track)
{
    return {
        .key = core::toQt(track.key),
        .sourceKind = core::toQt(track.sourceKind),
        .listingRevision = core::toQt(track.listingRevision),
        .fontKeys = core::listToQt(track.fontKeys),
        .index = track.index,
        .language = core::toQt(track.language),
        .title = core::toQt(track.title),
        .codec = core::toQt(track.codec),
        .isDefault = track.isDefault,
        .isForced = track.isForced,
        .isSdh = track.isSdh,
        .isText = track.isText,
    };
}

client::SubtitleTrack trackToCore(const SubtitleTrackOption &track)
{
    return {
        .key = core::toCore(track.key),
        .sourceKind = core::toCore(track.sourceKind),
        .listingRevision = core::toCore(track.listingRevision),
        .fontKeys = core::listToCore(track.fontKeys),
        .index = track.index,
        .language = core::toCore(track.language),
        .title = core::toCore(track.title),
        .codec = core::toCore(track.codec),
        .isDefault = track.isDefault,
        .isForced = track.isForced,
        .isSdh = track.isSdh,
        .isText = track.isText,
    };
}

client::AudioSelection selectionToCore(const AudioSelection &selection)
{
    return {
        .version = selection.version,
        .choice = selection.choice.transform([](const AudioChoice &choice) {
            return client::AudioChoice{.language = core::toCore(choice.language), .channels = choice.channels, .commentary = choice.commentary};
        }),
        .effectiveTrackKey = core::toCore(selection.effectiveTrackKey),
        .source = core::toCore(selection.source),
    };
}

client::SubtitleSelection selectionToCore(const SubtitleSelection &selection)
{
    return {
        .version = selection.version,
        .choice = selection.choice.transform([](const SubtitleChoice &choice) {
            return client::SubtitleChoice{
                .mode = core::toCore(choice.mode),
                .language = choice.language.transform(core::toCore),
                .forced = choice.forced,
                .sdh = choice.sdh,
                .title = choice.title.transform(core::toCore),
            };
        }),
        .effectiveTrackKey = core::toCore(selection.effectiveTrackKey),
        .source = core::toCore(selection.source),
    };
}

/** The track that `choose` picks among the converted ones. */
template<class Option, class Choose>
std::optional<Option> trackOf(const QList<Option> &options, Choose choose)
{
    std::vector<decltype(trackToCore(options.first()))> tracks;
    for (const Option &option : options) tracks.push_back(trackToCore(option));
    const auto *track = choose(tracks);
    return track == nullptr ? std::nullopt : std::optional(options.at(track - tracks.data()));
}

} // namespace

VideoPlaybackInformation parseVideoPlaybackInformation(const QJsonObject &root)
{
    const auto information = client::readPlaybackInformation(core::jsonToCore(root));
    if (!information) return {};
    return {
        .valid = true,
        .qualityChoices = core::listToQt(information->qualityChoices, qualityToQt),
        .audioTracks = core::listToQt(information->audioTracks, audioToQt),
        .subtitleTracks = core::listToQt(information->subtitleTracks, subtitleToQt),
        .chapters = core::listToQt(information->chapters, [](const client::Chapter &chapter) {
            return PlaybackChapter{.start = chapter.start, .end = chapter.end, .title = core::toQt(chapter.title)};
        }),
        .preview = information->preview,
    };
}

VideoPlaybackInformation filePlaybackInformation(const QVariantList &tracks, const QVariantList &chapters,
                                                 double duration)
{
    static const QStringList imageCodecs{QStringLiteral("hdmv_pgs_subtitle"), QStringLiteral("dvd_subtitle"),
                                         QStringLiteral("dvb_subtitle"), QStringLiteral("xsub")};
    VideoPlaybackInformation information;
    information.valid = !tracks.isEmpty();
    for (const QVariant &value : tracks) {
        const QVariantMap map = value.toMap();
        // An external track counts its streams from zero again.
        if (map.value(QStringLiteral("external")).toBool()) continue;
        const QString type = map.value(QStringLiteral("type")).toString();
        const int index = map.value(QStringLiteral("ffIndex")).toInt();
        const QVariantMap raw = map.value(QStringLiteral("raw")).toMap();
        const QString codec = map.value(QStringLiteral("codec")).toString();
        if (type == QStringLiteral("audio")) {
            information.audioTracks.append({
                .key = QString::number(index),
                .index = index,
                .language = map.value(QStringLiteral("language")).toString(),
                .title = map.value(QStringLiteral("title")).toString(),
                .codec = codec,
                .channels = map.value(QStringLiteral("demuxChannelCount")).toInt(),
                .isDefault = raw.value(QStringLiteral("default")).toBool(),
                .isCommentary = raw.value(QStringLiteral("commentary")).toBool(),
            });
        } else if (type == QStringLiteral("sub")) {
            information.subtitleTracks.append({
                .key = QString::number(index),
                .sourceKind = QStringLiteral("embedded"),
                .index = index,
                .language = map.value(QStringLiteral("language")).toString(),
                .title = map.value(QStringLiteral("title")).toString(),
                .codec = codec,
                .isDefault = raw.value(QStringLiteral("default")).toBool(),
                .isForced = map.value(QStringLiteral("forced")).toBool(),
                .isSdh = map.value(QStringLiteral("hearingImpaired")).toBool(),
                .isText = !imageCodecs.contains(codec),
            });
        }
    }
    for (const QVariant &value : chapters) {
        const QVariantMap map = value.toMap();
        const double start = map.value(QStringLiteral("time")).toDouble();
        if (!information.chapters.isEmpty()) information.chapters.last().end = start;
        information.chapters.append({start, std::max(start, duration), map.value(QStringLiteral("title")).toString()});
    }
    return information;
}

AudioSelection selectionToQt(const client::AudioSelection &selection)
{
    return {
        .version = selection.version,
        .choice = selection.choice.transform([](const client::AudioChoice &choice) {
            return AudioChoice{.language = core::toQt(choice.language), .channels = choice.channels, .commentary = choice.commentary};
        }),
        .effectiveTrackKey = core::toQt(selection.effectiveTrackKey),
        .source = core::toQt(selection.source),
    };
}

SubtitleSelection selectionToQt(const client::SubtitleSelection &selection)
{
    return {
        .version = selection.version,
        .choice = selection.choice.transform([](const client::SubtitleChoice &choice) {
            return SubtitleChoice{
                .mode = core::toQt(choice.mode),
                .language = choice.language.transform(core::toQt),
                .forced = choice.forced,
                .sdh = choice.sdh,
                .title = choice.title.transform(core::toQt),
            };
        }),
        .effectiveTrackKey = core::toQt(selection.effectiveTrackKey),
        .source = core::toQt(selection.source),
    };
}

QList<IntroSegment> parseIntroSegments(const QJsonObject &root)
{
    return core::listToQt(client::readIntroSegments(core::jsonToCore(root)), [](const client::IntroSegment &segment) {
        return IntroSegment{.episodePublicId = core::toQt(segment.episodePublicId), .start = segment.start, .end = segment.end};
    });
}

std::optional<EpisodeSuccessor> parseEpisodeSuccessor(const QJsonObject &root)
{
    return client::readEpisodeSuccessor(core::jsonToCore(root)).transform([](const client::EpisodeSuccessor &successor) {
        return EpisodeSuccessor{
            .valid = true,
            .sourceEpisodeId = core::toQt(successor.sourceEpisodeId),
            .sourceVideoId = core::toQt(successor.sourceVideoId),
            .creditsStartSeconds = successor.creditsStartSeconds,
            .successor = successor.successor.transform(core::itemToQt),
            .fileEndSuccessor = successor.fileEndSuccessor.transform(core::itemToQt),
            .successorStartSeconds = successor.successorStartSeconds,
        };
    });
}

std::optional<bool> parseUserSettingBoolean(const QJsonObject &root, const QString &key)
{
    return client::readUserSwitch(core::jsonToCore(root), core::toCore(key));
}

std::optional<AudioTrackOption> resolveAudioTrack(const VideoPlaybackInformation &information, const AudioSelection &selection)
{
    return trackOf(information.audioTracks, [&](const auto &tracks) { return client::chosenTrack(tracks, selectionToCore(selection)); });
}

std::optional<SubtitleTrackOption> resolveSubtitleTrack(const VideoPlaybackInformation &information, const SubtitleSelection &selection)
{
    return trackOf(information.subtitleTracks, [&](const auto &tracks) { return client::chosenTrack(tracks, selectionToCore(selection)); });
}

std::optional<AudioTrackOption> discAudioTrack(const VideoPlaybackInformation &information, int stream, const QString &language)
{
    return trackOf(information.audioTracks, [&](const auto &tracks) { return client::discTrack(tracks, stream, core::toCore(language)); });
}

std::optional<SubtitleTrackOption> discSubtitleTrack(const VideoPlaybackInformation &information, int stream, const QString &language)
{
    return trackOf(information.subtitleTracks, [&](const auto &tracks) { return client::discTrack(tracks, stream, core::toCore(language)); });
}

QString audioTrackLabel(const AudioTrackOption &track)
{
    return core::toQt(client::audioTrackLabel(trackToCore(track)));
}

QString subtitleTrackLabel(const SubtitleTrackOption &track)
{
    return core::toQt(client::subtitleTrackLabel(trackToCore(track)));
}

} // namespace baander::playback
