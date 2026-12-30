#include "app/ui_mode_store.h"

#include <QDebug>

namespace baander::app {

namespace {

const QStringList kTvSizes{QStringLiteral("small"), QStringLiteral("normal"), QStringLiteral("large")};

} // namespace

UiModeStore::UiModeStore(QObject *parent)
    : UiModeStore(QString(), QString(), QProcessEnvironment::systemEnvironment(), parent)
{
}

UiModeStore::UiModeStore(const QString &settingsPath, const QString &cliOverride,
                         const QProcessEnvironment &environment, QObject *parent)
    : QObject(parent)
    , settings_(settingsPath.isEmpty()
          ? std::make_unique<QSettings>(QSettings::IniFormat, QSettings::UserScope,
                                        QStringLiteral("baander"), QStringLiteral("desktop"))
          : std::make_unique<QSettings>(settingsPath, QSettings::IniFormat))
    , tvBox_(defaultModeForEnvironment(environment) == QLatin1String(kTv))
{
    const QString cli = normalizeMode(cliOverride);
    const QString persisted = settings_->contains(QLatin1String(kModeKey))
        ? normalizeMode(settings_->value(QLatin1String(kModeKey)).toString())
        : QString();
    if (!cli.isEmpty()) mode_ = cli;
    else if (!persisted.isEmpty()) mode_ = persisted;
    else mode_ = defaultModeForEnvironment(environment);

    const QString size = settings_->value(QLatin1String(kTvSizeKey)).toString();
    // A TV box is watched from across the room.
    tvSize_ = kTvSizes.contains(size) ? size : tvBox_ ? QStringLiteral("large") : QStringLiteral("normal");
}

QString UiModeStore::settingsPath() const
{
    return settings_->fileName();
}

QString UiModeStore::normalizeMode(const QString &value)
{
    const QString lowered = value.trimmed().toLower();
    if (lowered == QLatin1String(kTv)) return QStringLiteral("tv");
    if (lowered == QLatin1String(kDesktop)) return QStringLiteral("desktop");
    return {};
}

QString UiModeStore::defaultModeForEnvironment(const QProcessEnvironment &environment)
{
    const QString kiosk = environment.value(QStringLiteral("BAANDER_TV_KIOSK")).trimmed().toLower();
    const QString session = environment.value(QStringLiteral("XDG_SESSION_DESKTOP")).trimmed();
    if (kiosk == QLatin1String("1") || kiosk == QLatin1String("true")
        || session == QLatin1String("baander-tv")) {
        return QStringLiteral("tv");
    }
    return QStringLiteral("desktop");
}

QString UiModeStore::parseCliMode(const QStringList &arguments, bool *present, QString *error)
{
    if (present) *present = false;
    if (error) error->clear();
    QString selected;
    for (qsizetype i = 1; i < arguments.size(); ++i) {
        const QString argument = arguments.at(i);
        if (argument == QLatin1String("--")) break;
        QString raw;
        if (argument == QLatin1String("--mode")) {
            if (i + 1 >= arguments.size()) {
                if (error) *error = QStringLiteral("Missing value for --mode; expected tv or desktop.");
                return {};
            }
            raw = arguments.at(++i);
        } else if (argument.startsWith(QLatin1String("--mode="))) {
            raw = argument.mid(QStringLiteral("--mode=").size());
        } else {
            continue;
        }
        const QString normalized = normalizeMode(raw);
        if (normalized.isEmpty()) {
            if (error) {
                *error = QStringLiteral("Unknown UI mode \"%1\"; expected tv or desktop.").arg(raw);
            }
            return {};
        }
        selected = normalized;
        if (present) *present = true;
    }
    return selected;
}

bool UiModeStore::setMode(const QString &mode)
{
    const QString normalized = normalizeMode(mode);
    if (normalized.isEmpty()) {
        qWarning() << "Ignoring unknown UI mode" << mode;
        return false;
    }
    settings_->setValue(QLatin1String(kModeKey), normalized);
    settings_->sync();
    if (mode_ == normalized) return true;
    mode_ = normalized;
    emit modeChanged();
    return true;
}

bool UiModeStore::switchToDesktop()
{
    return setMode(QStringLiteral("desktop"));
}

bool UiModeStore::switchToTv()
{
    return setMode(QStringLiteral("tv"));
}

void UiModeStore::toggleMode()
{
    setMode(isDesktop() ? QStringLiteral("tv") : QStringLiteral("desktop"));
}

bool UiModeStore::tvModeExplained() const
{
    return settings_->value(QLatin1String(kTvModeExplainedKey), false).toBool();
}

void UiModeStore::setTvModeExplained()
{
    settings_->setValue(QLatin1String(kTvModeExplainedKey), true);
}

void UiModeStore::changeTvSize()
{
    tvSize_ = kTvSizes[(kTvSizes.indexOf(tvSize_) + 1) % kTvSizes.size()];
    settings_->setValue(QLatin1String(kTvSizeKey), tvSize_);
    settings_->sync();
    emit tvSizeChanged();
}

} // namespace baander::app
