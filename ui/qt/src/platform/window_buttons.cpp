#include "platform/window_buttons.h"

#include <QSettings>

namespace baander::platform {

namespace {

/** KWin's own default for each side stands where no file sets it. */
QString lettersOf(const QString &side, const QString &unset, const QStringList &configFiles)
{
    const QString key = QStringLiteral("org.kde.kdecoration2/ButtonsOn") + side;
    for (const QString &file : configFiles) {
        const QSettings settings(file, QSettings::IniFormat);
        if (settings.contains(key)) return settings.value(key).toString();
    }
    return unset;
}

} // namespace

QVariantMap windowButtons(const QString &currentDesktop, const QStringList &configFiles)
{
    QString left;
    QString right = QStringLiteral("IAX");
    if (currentDesktop.split(QLatin1Char(':')).contains(QStringLiteral("KDE"), Qt::CaseInsensitive)) {
        left = lettersOf(QStringLiteral("Left"), left, configFiles);
        right = lettersOf(QStringLiteral("Right"), right, configFiles);
    }

    QStringList placed;
    const auto place = [&placed](const QString &letters) {
        QStringList side;
        for (const QChar letter : letters) {
            QString name;
            if (letter == QLatin1Char('I')) name = QStringLiteral("minimize");
            else if (letter == QLatin1Char('A')) name = QStringLiteral("maximize");
            else if (letter == QLatin1Char('X')) name = QStringLiteral("close");
            // KWin writes a side only when it is not the default, so the two can name one button twice.
            if (name.isEmpty() || placed.contains(name)) continue;
            placed.append(name);
            side.append(name);
        }
        return side;
    };
    const QStringList leftButtons = place(left);
    return {{QStringLiteral("left"), leftButtons}, {QStringLiteral("right"), place(right)}};
}

} // namespace baander::platform
