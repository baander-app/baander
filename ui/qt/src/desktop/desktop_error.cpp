#include "desktop/desktop_error.h"

#include <QDateTime>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonValue>
#include <QStringList>

#include <cmath>

namespace baander::desktop {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

int parseRetryAfter(const QByteArray &header)
{
    const QString text = QString::fromLatin1(header).trimmed();
    if (text.isEmpty()) return 0;
    bool ok = false;
    const int seconds = text.toInt(&ok);
    if (ok && seconds > 0) return seconds;
    const QDateTime date = QDateTime::fromString(text, Qt::RFC2822Date);
    if (date.isValid()) {
        const qint64 remaining = QDateTime::currentDateTimeUtc().secsTo(date.toUTC());
        return remaining > 0 ? static_cast<int>(remaining) : 1;
    }
    return 0;
}

QString codeText(const QJsonValue &value)
{
    if (value.isString()) return value.toString();
    if (value.isDouble()) return QString::number(value.toInt());
    return {};
}

QString validationMessage(const QJsonObject &object)
{
    QStringList messages;
    for (auto it = object.begin(); it != object.end(); ++it) {
        if (it.value().isString()) {
            messages.append(it.value().toString());
        } else if (it.value().isArray()) {
            for (const QJsonValue &entry : it.value().toArray()) {
                if (entry.isString() && !entry.toString().isEmpty()) messages.append(entry.toString());
            }
        }
    }
    return messages.join(QStringLiteral(" "));
}

} // namespace

QByteArray desktopHeader(const baander::core::ApiResponse &response, const QByteArray &name)
{
    for (const auto &header : response.headers) {
        if (header.first.compare(name, Qt::CaseInsensitive) == 0) return header.second;
    }
    return {};
}

DesktopApiError parseDesktopApiError(const baander::core::ApiResponse &response,
                                     const QString &fallback)
{
    DesktopApiError parsed;
    parsed.status = response.status;
    parsed.retryAfterSeconds = parseRetryAfter(desktopHeader(response, "Retry-After"));
    if (response.status == 0) {
        parsed.network = true;
        parsed.message = response.error.isEmpty()
                             ? QStringLiteral("The server cannot be reached.")
                             : QStringLiteral("The server cannot be reached: %1").arg(response.error);
        return parsed;
    }

    if (response.json.isObject()) {
        const QJsonObject root = response.json.object();
        const QJsonValue errorValue = root.value(QStringLiteral("error"));
        if (errorValue.isString()) {
            parsed.code = errorValue.toString();
            const QString description = root.value(QStringLiteral("error_description")).toString();
            parsed.message = description.isEmpty() ? parsed.code : description;
            return parsed;
        }
        if (errorValue.isObject()) {
            const QJsonObject error = errorValue.toObject();
            parsed.code = codeText(error.value(QStringLiteral("code")));
            const QJsonValue detailsValue = error.value(QStringLiteral("details"));
            if (detailsValue.isObject()) {
                const QJsonObject details = detailsValue.toObject();
                const QString reason = details.value(QStringLiteral("reason")).toString();
                if (!reason.isEmpty()) parsed.reason = reason;
                const QString violations = validationMessage(details);
                if (!violations.isEmpty()) {
                    parsed.fieldErrors = details;
                    parsed.hasValidationFields = true;
                    if (error.value(QStringLiteral("message")).toString().isEmpty()
                        || error.value(QStringLiteral("message")).toString() == QStringLiteral("Validation failed")) {
                        parsed.message = violations;
                    }
                }
            }
            if (parsed.message.isEmpty()) {
                parsed.message = error.value(QStringLiteral("message")).toString();
            }
            if (parsed.message.isEmpty() && parsed.hasValidationFields) parsed.message = validationMessage(parsed.fieldErrors);
            if (parsed.message.isEmpty() && !parsed.code.isEmpty()) parsed.message = parsed.code;
            if (!parsed.message.isEmpty()) return parsed;
        }
        const QString message = root.value(QStringLiteral("message")).toString();
        if (!message.isEmpty()) {
            parsed.message = message;
            return parsed;
        }
    }

    if (!fallback.isEmpty()) {
        parsed.message = fallback;
    } else if (response.status > 0) {
        parsed.message = QStringLiteral("The server answered with status %1.").arg(response.status);
    } else {
        parsed.message = QStringLiteral("The request failed.");
    }
    return parsed;
}

QString normalizeDeviceUserCode(const QString &text)
{
    QString normalized;
    normalized.reserve(8);
    for (const QChar character : text) {
        const QChar upper = character.toUpper();
        if ((upper >= QLatin1Char('A') && upper <= QLatin1Char('Z'))
            || (upper >= QLatin1Char('0') && upper <= QLatin1Char('9'))) {
            normalized.append(upper);
            if (normalized.size() == 8) break;
        }
    }
    return normalized;
}

} // namespace baander::desktop
