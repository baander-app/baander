#include "playback/media_preferences.h"

#include <QJsonArray>
#include <QJsonValue>
#include <QLocale>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

QJsonObject dataObject(const QJsonObject &root)
{
    const QJsonValue data = root.value(QStringLiteral("data"));
    return data.isObject() ? data.toObject() : root;
}

QString stringValue(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    return value.isString() ? value.toString() : QString();
}

std::optional<int> optionalInt(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isDouble()) return value.toInt();
    return std::nullopt;
}

std::optional<double> optionalNumber(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (!value.isDouble()) return std::nullopt;
    const double number = value.toDouble();
    if (!std::isfinite(number)) return std::nullopt;
    return number;
}

std::optional<QString> optionalString(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isString()) return value.toString();
    return std::nullopt;
}

std::optional<bool> optionalBool(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isBool()) return value.toBool();
    return std::nullopt;
}

} // namespace

VideoPlaybackInformation parseVideoPlaybackInformation(const QJsonObject &root)
{
    VideoPlaybackInformation information;
    const QJsonObject data = dataObject(root);
    if (!data.contains(QStringLiteral("audioTracks")) || !data.contains(QStringLiteral("subtitleTracks"))) {
        return information;
    }
    information.valid = true;

    const QJsonArray qualities = data.value(QStringLiteral("qualityChoices")).toArray();
    for (const QJsonValue &value : qualities) {
        if (!value.isObject()) continue;
        const QJsonObject object = value.toObject();
        QualityChoiceOption choice;
        choice.id = stringValue(object, QStringLiteral("id"));
        if (choice.id.isEmpty()) continue;
        choice.label = stringValue(object, QStringLiteral("label"));
        if (choice.label.isEmpty()) choice.label = choice.id;
        choice.width = optionalInt(object, QStringLiteral("width")).value_or(0);
        choice.height = optionalInt(object, QStringLiteral("height")).value_or(0);
        information.qualityChoices.append(choice);
    }

    const QJsonArray audio = data.value(QStringLiteral("audioTracks")).toArray();
    for (const QJsonValue &value : audio) {
        if (!value.isObject()) continue;
        const QJsonObject object = value.toObject();
        AudioTrackOption track;
        track.key = stringValue(object, QStringLiteral("key"));
        if (track.key.isEmpty()) continue;
        track.index = optionalInt(object, QStringLiteral("index"));
        track.language = stringValue(object, QStringLiteral("language"));
        track.title = stringValue(object, QStringLiteral("title"));
        track.codec = stringValue(object, QStringLiteral("codec"));
        track.channels = optionalInt(object, QStringLiteral("channels")).value_or(0);
        track.isDefault = optionalBool(object, QStringLiteral("isDefault")).value_or(false);
        track.isCommentary = optionalBool(object, QStringLiteral("isCommentary")).value_or(false);
        information.audioTracks.append(track);
    }

    const QJsonArray subtitles = data.value(QStringLiteral("subtitleTracks")).toArray();
    for (const QJsonValue &value : subtitles) {
        if (!value.isObject()) continue;
        const QJsonObject object = value.toObject();
        SubtitleTrackOption track;
        track.key = stringValue(object, QStringLiteral("key"));
        if (track.key.isEmpty()) continue;
        track.sourceKind = stringValue(object, QStringLiteral("sourceKind"));
        track.listingRevision = stringValue(object, QStringLiteral("listingRevision"));
        for (const QJsonValue &font : object.value(QStringLiteral("fontKeys")).toArray()) {
            if (font.isString() && !font.toString().isEmpty()) track.fontKeys.append(font.toString());
        }
        track.index = optionalInt(object, QStringLiteral("index"));
        track.language = stringValue(object, QStringLiteral("language"));
        track.title = stringValue(object, QStringLiteral("title"));
        track.codec = stringValue(object, QStringLiteral("codec"));
        track.isDefault = optionalBool(object, QStringLiteral("isDefault")).value_or(false);
        track.isForced = optionalBool(object, QStringLiteral("isForced")).value_or(false);
        track.isSdh = optionalBool(object, QStringLiteral("isSdh")).value_or(false);
        track.isText = optionalBool(object, QStringLiteral("isText")).value_or(true);
        information.subtitleTracks.append(track);
    }

    const QJsonArray chapters = data.value(QStringLiteral("chapters")).toArray();
    for (const QJsonValue &value : chapters) {
        if (!value.isObject()) continue;
        const QJsonObject object = value.toObject();
        PlaybackChapter chapter;
        chapter.start = optionalNumber(object, QStringLiteral("start")).value_or(0);
        chapter.end = optionalNumber(object, QStringLiteral("end")).value_or(chapter.start);
        chapter.title = stringValue(object, QStringLiteral("title"));
        information.chapters.append(chapter);
    }

    const QJsonObject sheet = data.value(QStringLiteral("preview")).toObject();
    TimelinePreview preview;
    preview.interval = optionalNumber(sheet, QStringLiteral("interval")).value_or(0);
    preview.width = sheet.value(QStringLiteral("width")).toInt();
    preview.height = sheet.value(QStringLiteral("height")).toInt();
    preview.columns = sheet.value(QStringLiteral("columns")).toInt();
    preview.count = sheet.value(QStringLiteral("count")).toInt();
    if (stringValue(sheet, QStringLiteral("state")) == QStringLiteral("ready") && preview.interval > 0
        && preview.width > 0 && preview.height > 0 && preview.columns > 0 && preview.count > 0) {
        information.preview = preview;
    }
    return information;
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

std::optional<AudioSelection> parseAudioSelection(const QJsonObject &root)
{
    const QJsonObject data = dataObject(root);
    if (data.isEmpty() || !data.contains(QStringLiteral("version"))
        || !data.contains(QStringLiteral("effectiveTrackKey"))) {
        return std::nullopt;
    }
    AudioSelection selection;
    selection.valid = true;
    selection.version = optionalInt(data, QStringLiteral("version")).value_or(0);
    selection.effectiveTrackKey = stringValue(data, QStringLiteral("effectiveTrackKey"));
    selection.source = stringValue(data, QStringLiteral("source"));
    if (selection.source.isEmpty()) selection.source = QStringLiteral("source");
    const QJsonValue choice = data.value(QStringLiteral("choice"));
    if (choice.isObject()) {
        const QJsonObject object = choice.toObject();
        AudioChoice parsed;
        parsed.language = stringValue(object, QStringLiteral("language"));
        parsed.channels = optionalInt(object, QStringLiteral("channels")).value_or(1);
        parsed.commentary = optionalBool(object, QStringLiteral("commentary")).value_or(false);
        selection.choice = parsed;
    }
    return selection;
}

std::optional<SubtitleSelection> parseSubtitleSelection(const QJsonObject &root)
{
    const QJsonObject data = dataObject(root);
    if (data.isEmpty() || !data.contains(QStringLiteral("version"))
        || !data.contains(QStringLiteral("effectiveTrackKey"))) {
        return std::nullopt;
    }
    SubtitleSelection selection;
    selection.valid = true;
    selection.version = optionalInt(data, QStringLiteral("version")).value_or(0);
    selection.effectiveTrackKey = stringValue(data, QStringLiteral("effectiveTrackKey"));
    selection.source = stringValue(data, QStringLiteral("source"));
    if (selection.source.isEmpty()) selection.source = QStringLiteral("source");
    const QJsonValue choice = data.value(QStringLiteral("choice"));
    if (choice.isObject()) {
        const QJsonObject object = choice.toObject();
        SubtitleChoice parsed;
        parsed.mode = stringValue(object, QStringLiteral("mode"));
        if (parsed.mode.isEmpty()) parsed.mode = QStringLiteral("off");
        parsed.language = optionalString(object, QStringLiteral("language"));
        parsed.forced = optionalBool(object, QStringLiteral("forced"));
        parsed.sdh = optionalBool(object, QStringLiteral("sdh"));
        parsed.title = optionalString(object, QStringLiteral("title"));
        selection.choice = parsed;
    }
    return selection;
}

QList<IntroSegment> parseIntroSegments(const QJsonObject &root)
{
    const QJsonObject data = dataObject(root);
    const QJsonArray segments = data.value(QStringLiteral("segments")).toArray();
    QList<IntroSegment> result;
    for (const QJsonValue &value : segments) {
        if (!value.isObject()) continue;
        const QJsonObject object = value.toObject();
        IntroSegment segment;
        segment.episodePublicId = stringValue(object, QStringLiteral("episodePublicId"));
        segment.type = stringValue(object, QStringLiteral("type"));
        if (segment.type != QStringLiteral("intro")) continue;
        const auto start = optionalNumber(object, QStringLiteral("start"));
        const auto end = optionalNumber(object, QStringLiteral("end"));
        if (!start || !end || *start < 0 || *end <= *start) continue;
        segment.start = *start;
        segment.end = *end;
        result.append(segment);
    }
    return result;
}

std::optional<EpisodeSuccessor> parseEpisodeSuccessor(const QJsonObject &root)
{
    const QJsonObject data = dataObject(root);
    if (data.isEmpty() || !data.contains(QStringLiteral("sourceEpisodeId"))) return std::nullopt;
    EpisodeSuccessor successor;
    successor.valid = true;
    successor.sourceEpisodeId = stringValue(data, QStringLiteral("sourceEpisodeId"));
    successor.sourceVideoId = stringValue(data, QStringLiteral("sourceVideoId"));
    successor.fileHash = stringValue(data, QStringLiteral("fileHash"));
    successor.fileEndSourceEpisodeId = stringValue(data, QStringLiteral("fileEndSourceEpisodeId"));
    successor.sourceDurationSeconds = optionalNumber(data, QStringLiteral("sourceDurationSeconds"));
    successor.creditsStartSeconds = optionalNumber(data, QStringLiteral("creditsStartSeconds"));
    successor.successorStartSeconds = optionalNumber(data, QStringLiteral("successorStartSeconds"));
    const QJsonValue next = data.value(QStringLiteral("successor"));
    if (next.isObject()) successor.successor = core::viewingItemFromJson(next.toObject());
    const QJsonValue fileEnd = data.value(QStringLiteral("fileEndSuccessor"));
    if (fileEnd.isObject()) successor.fileEndSuccessor = core::viewingItemFromJson(fileEnd.toObject());
    return successor;
}

std::optional<bool> parseUserSettingBoolean(const QJsonObject &root, const QString &key)
{
    const QJsonValue data = root.value(QStringLiteral("data"));
    const QJsonArray entries = data.isArray() ? data.toArray() : QJsonArray{data.toObject()};
    for (const QJsonValue &value : entries) {
        if (!value.isObject()) continue;
        const QJsonObject entry = value.toObject();
        if (entry.value(QStringLiteral("key")).toString() != key) continue;
        const QJsonValue setting = entry.value(QStringLiteral("value"));
        if (setting.isBool()) return setting.toBool();
    }
    return std::nullopt;
}

std::optional<AudioTrackOption> resolveAudioTrack(const VideoPlaybackInformation &information,
                                                  const AudioSelection &selection)
{
    const bool allowCommentary = selection.choice && selection.choice->commentary;
    const auto findKey = [&](const QString &key) -> std::optional<AudioTrackOption> {
        if (key.isEmpty()) return std::nullopt;
        for (const AudioTrackOption &track : information.audioTracks) {
            if (track.key != key) continue;
            if (track.isCommentary && !allowCommentary) return std::nullopt;
            return track;
        }
        return std::nullopt;
    };
    if (const auto resolved = findKey(selection.effectiveTrackKey)) return resolved;

    const AudioTrackOption *defaultTrack = nullptr;
    const AudioTrackOption *firstTrack = nullptr;
    const AudioTrackOption *defaultNonCommentary = nullptr;
    const AudioTrackOption *firstNonCommentary = nullptr;
    for (const AudioTrackOption &track : information.audioTracks) {
        if (firstTrack == nullptr) firstTrack = &track;
        if (track.isDefault && defaultTrack == nullptr) defaultTrack = &track;
        if (track.isCommentary) continue;
        if (firstNonCommentary == nullptr) firstNonCommentary = &track;
        if (track.isDefault) defaultNonCommentary = &track;
    }
    const AudioTrackOption *chosen = nullptr;
    if (allowCommentary) {
        chosen = defaultTrack != nullptr ? defaultTrack : firstTrack;
    } else {
        chosen = defaultNonCommentary != nullptr ? defaultNonCommentary : firstNonCommentary;
    }
    if (chosen == nullptr) return std::nullopt;
    return *chosen;
}

std::optional<SubtitleTrackOption> resolveSubtitleTrack(const VideoPlaybackInformation &information,
                                                        const SubtitleSelection &selection)
{
    if (selection.effectiveTrackKey.isEmpty()) return std::nullopt;
    for (const SubtitleTrackOption &track : information.subtitleTracks) {
        if (track.key == selection.effectiveTrackKey) return track;
    }
    return std::nullopt;
}

namespace {

/** ISO 639-1 and both ISO 639-2 forms compare equal; an empty or unknown code gives AnyLanguage. */
QLocale::Language languageOf(const QString &code)
{
    const QString primary = code.trimmed().section(QLatin1Char('-'), 0, 0);
    return primary.isEmpty() ? QLocale::AnyLanguage : QLocale::codeToLanguage(primary);
}

/**
 * The track that plays a disc's logical stream. The stream number is the track's place in the
 * list when the disc declares every stream; a track of another language there means the list
 * skips an undeclared stream, so the stream is counted among the tracks of its own language.
 */
template<typename Track>
std::optional<Track> discStreamTrack(const QList<Track> &tracks, int stream, const QString &language)
{
    if (stream < 0) return std::nullopt;
    const std::optional<Track> placed = stream < tracks.size() ? std::optional<Track>(tracks.at(stream))
                                                               : std::nullopt;
    const QLocale::Language wanted = languageOf(language);
    if (wanted == QLocale::AnyLanguage) return placed;
    if (placed) {
        const QLocale::Language found = languageOf(placed->language);
        if (found == wanted || found == QLocale::AnyLanguage) return placed;
    }
    QList<Track> sameLanguage;
    int before = 0;
    for (int i = 0; i < tracks.size(); ++i) {
        if (languageOf(tracks.at(i).language) != wanted) continue;
        if (i < stream) ++before;
        sameLanguage.append(tracks.at(i));
    }
    if (sameLanguage.isEmpty()) return placed;
    return sameLanguage.at(std::min<qsizetype>(before, sameLanguage.size() - 1));
}

} // namespace

std::optional<AudioTrackOption> discAudioTrack(const VideoPlaybackInformation &information, int stream,
                                               const QString &language)
{
    return discStreamTrack(information.audioTracks, stream, language);
}

std::optional<SubtitleTrackOption> discSubtitleTrack(const VideoPlaybackInformation &information, int stream,
                                                     const QString &language)
{
    QList<SubtitleTrackOption> embedded;
    for (const SubtitleTrackOption &track : information.subtitleTracks) {
        if (track.sourceKind == QStringLiteral("embedded")) embedded.append(track);
    }
    return discStreamTrack(embedded, stream, language);
}

QString audioTrackLabel(const AudioTrackOption &track)
{
    QString label = track.title.trimmed();
    if (label.isEmpty()) label = track.language.trimmed().toUpper();
    if (label.isEmpty()) label = track.key;
    QStringList details;
    if (!track.codec.isEmpty()) details.append(track.codec.toUpper());
    if (track.channels > 0) details.append(QStringLiteral("%1 ch").arg(track.channels));
    if (track.isCommentary) details.append(QStringLiteral("Commentary"));
    if (!details.isEmpty()) label += QStringLiteral(" · ") + details.join(QStringLiteral(" · "));
    return label;
}

QString subtitleTrackLabel(const SubtitleTrackOption &track)
{
    QString label = track.title.trimmed();
    if (label.isEmpty()) label = track.language.trimmed().toUpper();
    if (label.isEmpty()) label = track.key;
    QStringList details;
    if (track.isForced) details.append(QStringLiteral("Forced"));
    if (track.isSdh) details.append(QStringLiteral("SDH"));
    if (!details.isEmpty()) label += QStringLiteral(" · ") + details.join(QStringLiteral(" · "));
    return label;
}

} // namespace baander::playback
