#include "qualify.h"
#include "system_probes.h"

#include "core/identity.h"

#include <QCoreApplication>
#include <QFile>
#include <QGuiApplication>
#include <QIcon>
#include <QJsonDocument>
#include <QJsonObject>
#include <QQmlApplicationEngine>
#include <QTextStream>
#include <QUrl>
#include <QStringConverter>
#include <QtQml/qqmlextensionplugin.h>

#include <cmath>
#include <memory>
#include <optional>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_QualifyPlugin)

using namespace baander::qualify;

namespace {

struct CliOptions
{
    bool json = false;
    bool noWindow = false;
    bool sample = false;
    double windowSeconds = kDefaultPlaybackWindowSeconds;
    QString fixturePath;
    QString error;
};

void printUsage(QTextStream &out)
{
    out << "Usage: baander-qualify [options]\n"
           "\n"
           "Checks the TV box's HDR10 output, hardware decoding, audio passthrough,\n"
           "bit-perfect output, HDMI-CEC, gamepad, TPM key storage and kiosk session.\n"
           "Without --json or --no-window, it shows the results full screen on the TV.\n"
           "\n"
           "Options:\n"
           "  --json               Run the checks and print JSON to stdout; no window\n"
           "  --no-window          Run the checks and print PASS/FAIL/SKIP lines; no window\n"
           "  --window-seconds N   Dropped-frame window for decode checks (default 60)\n"
           "  --fixture PATH       Format a recorded result JSON instead of probing\n"
           "  --sample             Format the built-in sample result instead of probing\n"
           "  --help, -h           Show this help\n"
           "\n"
           "Exit status: 0 when no check failed (skips are allowed), 1 when a check failed,\n"
           "2 for a usage error or unreadable fixture.\n";
}

CliOptions parseArguments(const QStringList &arguments)
{
    CliOptions options;
    for (qsizetype i = 0; i < arguments.size(); ++i) {
        const QString &argument = arguments.at(i);
        if (argument == QStringLiteral("--json")) {
            options.json = true;
        } else if (argument == QStringLiteral("--no-window")) {
            options.noWindow = true;
        } else if (argument == QStringLiteral("--sample")) {
            options.sample = true;
        } else if (argument == QStringLiteral("--fixture")) {
            if (i + 1 >= arguments.size()) {
                options.error = QStringLiteral("--fixture needs a path.");
                return options;
            }
            options.fixturePath = arguments.at(++i);
        } else if (argument == QStringLiteral("--window-seconds")) {
            if (i + 1 >= arguments.size()) {
                options.error = QStringLiteral("--window-seconds needs a number.");
                return options;
            }
            bool ok = false;
            const double value = arguments.at(++i).toDouble(&ok);
            if (!ok || !std::isfinite(value) || value <= 0.0) {
                options.error = QStringLiteral("--window-seconds must be a positive number.");
                return options;
            }
            options.windowSeconds = value;
        } else {
            options.error = QStringLiteral("Unknown option: %1").arg(argument);
            return options;
        }
    }
    if (options.sample && !options.fixturePath.isEmpty()) {
        options.error = QStringLiteral("Use either --sample or --fixture, not both.");
    }
    return options;
}

std::optional<Report> loadFixture(const QString &path, QString *error)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) {
        if (error != nullptr) *error = QStringLiteral("Could not read fixture %1: %2").arg(path, file.errorString());
        return std::nullopt;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(file.readAll(), &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        if (error != nullptr) {
            *error = QStringLiteral("Fixture %1 is not a JSON object: %2").arg(path, parseError.errorString());
        }
        return std::nullopt;
    }
    return Report::fromJson(document.object(), error);
}

void writeText(QTextStream &out, const QString &text)
{
    out << text;
    out.flush();
}

} // namespace

int main(int argc, char *argv[])
{
    QStringList arguments;
    for (int i = 1; i < argc; ++i) arguments.append(QString::fromLocal8Bit(argv[i]));

    bool helpRequested = arguments.contains(QStringLiteral("--help")) || arguments.contains(QStringLiteral("-h"));
    if (helpRequested) {
        QTextStream out(stdout);
        out.setEncoding(QStringConverter::Utf8);
        printUsage(out);
        return 0;
    }

    const CliOptions options = parseArguments(arguments);
    if (!options.error.isEmpty()) {
        QTextStream err(stderr);
        err.setEncoding(QStringConverter::Utf8);
        err << options.error << "\n\n";
        printUsage(err);
        return 2;
    }

    const bool headless = options.json || options.noWindow;
    std::unique_ptr<QCoreApplication> application;
    if (headless) {
        application = std::make_unique<QCoreApplication>(argc, argv);
    } else {
        baander::core::identity::apply();
        auto gui = std::make_unique<QGuiApplication>(argc, argv);
        QGuiApplication::setApplicationDisplayName(QStringLiteral("Bånder TV qualification"));
        QGuiApplication::setDesktopFileName(baander::core::identity::appId.toString());
        QGuiApplication::setOrganizationDomain(QStringLiteral("baander.app"));
        QGuiApplication::setWindowIcon(QIcon::fromTheme(QStringLiteral("app.baander")));
        application = std::move(gui);
    }

    std::optional<Report> report;
    if (!options.fixturePath.isEmpty()) {
        QString error;
        report = loadFixture(options.fixturePath, &error);
        if (!report) {
            QTextStream err(stderr);
            err.setEncoding(QStringConverter::Utf8);
            err << error << "\n";
            return 2;
        }
    } else if (options.sample) {
        report = sampleReport();
    } else {
        report = runQualification(systemProbeSet(), options.windowSeconds);
    }

    QTextStream out(stdout);
    out.setEncoding(QStringConverter::Utf8);
    if (options.json) {
        out << QString::fromUtf8(QJsonDocument(report->toJson()).toJson(QJsonDocument::Indented));
        out.flush();
        return report->exitCode();
    }

    writeText(out, report->toText());
    if (headless) return report->exitCode();

    QQmlApplicationEngine engine;
    QObject::connect(&engine, &QQmlApplicationEngine::objectCreationFailed, application.get(),
                     [] { QCoreApplication::exit(2); }, Qt::QueuedConnection);
    engine.loadFromModule(QStringLiteral("Baander.Qualify"), QStringLiteral("QualifyWindow"));
    if (engine.rootObjects().isEmpty()) return 2;
    QObject *root = engine.rootObjects().first();
    root->setProperty("results", report->toVariantList());
    root->setProperty("overallStatus", report->overallStatus());
    root->setProperty("summaryText", report->summaryText());
    const int eventLoopStatus = application->exec();
    if (eventLoopStatus != 0) return eventLoopStatus;
    return report->exitCode();
}
