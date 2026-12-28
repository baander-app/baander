#include "playback/equalizer_chain.h"

#include "playback/ffmpeg_compressor.h"

#include <algorithm>
#include <cmath>
#include <utility>
#include <variant>

namespace baander::playback {

namespace {

QString number(double value)
{
    return QString::number(value, 'g', 12);
}

/** A filter of libavfilter for each kind of stage. */
struct FilterText
{
    QString operator()(const client::Gain &gain) const
    {
        return QStringLiteral("volume=volume=%1").arg(number(gain.factor));
    }

    QString operator()(const client::Biquad &filter) const
    {
        return QStringLiteral("biquad=a0=1:b0=%1:b1=%2:b2=%3:a1=%4:a2=%5:precision=f64")
            .arg(number(filter.b0), number(filter.b1), number(filter.b2), number(filter.a1), number(filter.a2));
    }

    QString operator()(const client::Compressor &compressor) const
    {
        // The threshold and the knee are factors here.
        const FfmpegCompressor closest = FfmpegCompressor::closestTo(compressor);
        return QStringLiteral("acompressor=threshold=%1:ratio=%2:knee=%3:attack=%4:release=%5:detection=rms:link=average")
            .arg(number(std::pow(10.0, closest.thresholdDb / 20.0)), number(closest.ratio),
                 number(std::pow(10.0, closest.kneeDb / 20.0)), number(compressor.attack), number(compressor.release));
    }

    QString operator()(const client::ChannelMatrix &matrix) const
    {
        const auto channel = [&matrix](QLatin1StringView own, QLatin1StringView other) {
            return number(matrix.direct) + QLatin1Char('*') + own
                + QLatin1Char(matrix.cross < 0 ? '-' : '+') + number(std::abs(matrix.cross)) + QLatin1Char('*') + other;
        };
        return QStringLiteral("pan=stereo|c0=%1|c1=%2")
            .arg(channel(QLatin1StringView("c0"), QLatin1StringView("c1")), channel(QLatin1StringView("c1"), QLatin1StringView("c0")));
    }

    QString operator()(const client::Limiter &limiter) const
    {
        return QStringLiteral("alimiter=limit=%1:level=0:asc=0").arg(number(limiter.limit));
    }
};

} // namespace

std::optional<QList<FilterCommand>> EqualizerChain::commandsBetween(const QStringList &from, const QStringList &to)
{
    static const QStringList adjustable{QStringLiteral("volume"), QStringLiteral("biquad"),
                                        QStringLiteral("acompressor")};
    if (from.size() != to.size()) return std::nullopt;
    QList<FilterCommand> commands;
    for (qsizetype index = 0; index < to.size(); ++index) {
        if (from.at(index) == to.at(index)) continue;
        const QString name = to.at(index).section(QLatin1Char('='), 0, 0);
        if (name != from.at(index).section(QLatin1Char('='), 0, 0) || !adjustable.contains(name)) return std::nullopt;
        const QStringList before = from.at(index).section(QLatin1Char('='), 1).split(QLatin1Char(':'));
        const QStringList after = to.at(index).section(QLatin1Char('='), 1).split(QLatin1Char(':'));
        for (qsizetype option = 0; option < after.size(); ++option) {
            if (before.value(option) == after.at(option)) continue;
            commands.append({.key = after.at(option).section(QLatin1Char('='), 0, 0),
                             .value = after.at(option).section(QLatin1Char('='), 1),
                             .target = QStringLiteral("Parsed_%1_%2").arg(name).arg(index)});
        }
    }
    return commands;
}

FilterGraph EqualizerChain::graphOf(QStringList filters)
{
    const QString lavfi = filters.join(QLatin1Char(','));
    return {.lavfi = lavfi, .mpvAudioFilter = QStringLiteral("@baander:lavfi=[%1]").arg(lavfi), .stages = std::move(filters)};
}

FilterGraph EqualizerChain::build(const std::vector<client::SoundStage> &stages)
{
    QStringList filters;
    bool stereo = false;
    for (const client::SoundStage &stage : stages) {
        if (std::holds_alternative<client::ChannelMatrix>(stage) && !std::exchange(stereo, true)) {
            filters.append(QStringLiteral("aformat=channel_layouts=stereo"));
        }
        filters.append(std::visit(FilterText(), stage));
    }
    return graphOf(std::move(filters));
}

} // namespace baander::playback
