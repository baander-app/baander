#include "desktop/client_script.h"

#include "core/bridge/convert.h"

#include <QJsonObject>
#include <QQmlEngine>

namespace baander::desktop {

QJSValue scriptOf(const QObject *object, const client::Json &json)
{
    QJSEngine *engine = qmlEngine(object);
    if (engine == nullptr) engine = qjsEngine(object);
    if (engine == nullptr) return {};
    // The engine's own parser is faster than setting thousands of properties from here.
    return engine->globalObject().property(QStringLiteral("JSON")).property(QStringLiteral("parse")).call({core::toQt(json.dump())});
}

QString failureText(const client::Json &failure)
{
    const QString message = core::toQt(failure["message"].string());
    const auto wait = failure["retryAfterSeconds"].integer();
    if (wait <= 0) return message;
    return message + QStringLiteral(" Try again in %1 %2.").arg(wait).arg(wait == 1 ? QStringLiteral("second") : QStringLiteral("seconds"));
}

client::Json parametersToCore(const QVariantMap &parameters)
{
    return core::jsonToCore(QJsonObject::fromVariantMap(parameters));
}

} // namespace baander::desktop
