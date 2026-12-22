#pragma once

#include "core/viewing_model.h"

#include <QJsonObject>
#include <QList>
#include <QString>
#include <QStringList>
#include <QVariantList>

#include <optional>

namespace baander::playback {

/** One manual quality from `/api/videos/{publicId}/playback-information`. */
struct QualityChoiceOption
{
    QString id;
    QString label;
    int width = 0;
    int height = 0;
};

/** One audio stream from `/api/videos/{publicId}/playback-information`. */
struct AudioTrackOption
{
    QString key;
    std::optional<int> index;
    QString language;
    QString title;
    QString codec;
    int channels = 0;
    bool isDefault = false;
    bool isCommentary = false;
};

/** One subtitle stream from `/api/videos/{publicId}/playback-information`. */
struct SubtitleTrackOption
{
    QString key;
    QString sourceKind;
    QString listingRevision;
    QStringList fontKeys;
    std::optional<int> index;
    QString language;
    QString title;
    QString codec;
    bool isDefault = false;
    bool isForced = false;
    bool isSdh = false;
    bool isText = true;
};

struct PlaybackChapter
{
    double start = 0;
    double end = 0;
    QString title;
};

/** A sheet of video frames, one every `interval` seconds, in rows of `columns` cells of equal size. */
struct TimelinePreview
{
    double interval = 0;
    int width = 0;
    int height = 0;
    int columns = 0;
    int count = 0;
};

struct VideoPlaybackInformation
{
    bool valid = false;
    QList<QualityChoiceOption> qualityChoices;
    QList<AudioTrackOption> audioTracks;
    QList<SubtitleTrackOption> subtitleTracks;
    QList<PlaybackChapter> chapters;
    /** Empty until the server has made the sheet. */
    std::optional<TimelinePreview> preview;
};

struct AudioChoice
{
    QString language;
    int channels = 1;
    bool commentary = false;
};

struct AudioSelection
{
    bool valid = false;
    int version = 0;
    std::optional<AudioChoice> choice;
    QString effectiveTrackKey;
    QString source = QStringLiteral("source");
};

struct SubtitleChoice
{
    QString mode = QStringLiteral("off");
    std::optional<QString> language;
    std::optional<bool> forced;
    std::optional<bool> sdh;
    std::optional<QString> title;
};

struct SubtitleSelection
{
    bool valid = false;
    int version = 0;
    std::optional<SubtitleChoice> choice;
    QString effectiveTrackKey;
    QString source = QStringLiteral("source");
};

struct IntroSegment
{
    QString episodePublicId;
    QString type = QStringLiteral("intro");
    double start = 0;
    double end = 0;
};

struct EpisodeSuccessor
{
    bool valid = false;
    QString sourceEpisodeId;
    QString sourceVideoId;
    QString fileHash;
    QString fileEndSourceEpisodeId;
    std::optional<double> sourceDurationSeconds;
    std::optional<double> creditsStartSeconds;
    std::optional<core::ViewingItem> successor;
    std::optional<core::ViewingItem> fileEndSuccessor;
    std::optional<double> successorStartSeconds;
};

VideoPlaybackInformation parseVideoPlaybackInformation(const QJsonObject &root);
/**
 * What mpv found in a file: its embedded tracks from normalizeTrackList(), whose keys are the FFmpeg
 * stream indexes, and its chapter-list, in which a chapter ends where the next one starts.
 */
VideoPlaybackInformation filePlaybackInformation(const QVariantList &tracks, const QVariantList &chapters,
                                                 double duration);
std::optional<AudioSelection> parseAudioSelection(const QJsonObject &root);
std::optional<SubtitleSelection> parseSubtitleSelection(const QJsonObject &root);
QList<IntroSegment> parseIntroSegments(const QJsonObject &root);
std::optional<EpisodeSuccessor> parseEpisodeSuccessor(const QJsonObject &root);
std::optional<bool> parseUserSettingBoolean(const QJsonObject &root, const QString &key);

/**
 * Applies the server's resolved track key to the episode's own inventory. The saved choice stays
 * untouched: when a remembered language has no matching track the server names a substitute key,
 * and this selects that track without rewriting the choice.
 */
std::optional<AudioTrackOption> resolveAudioTrack(const VideoPlaybackInformation &information,
                                                  const AudioSelection &selection);
std::optional<SubtitleTrackOption> resolveSubtitleTrack(const VideoPlaybackInformation &information,
                                                        const SubtitleSelection &selection);

/** The playback track that carries a disc's logical audio stream. */
std::optional<AudioTrackOption> discAudioTrack(const VideoPlaybackInformation &information, int stream,
                                               const QString &language);
/** The embedded playback track that carries a disc's logical subpicture stream. */
std::optional<SubtitleTrackOption> discSubtitleTrack(const VideoPlaybackInformation &information, int stream,
                                                     const QString &language);

QString audioTrackLabel(const AudioTrackOption &track);
QString subtitleTrackLabel(const SubtitleTrackOption &track);

} // namespace baander::playback
