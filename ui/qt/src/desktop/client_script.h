#pragma once

#include "baander/client/base/json.h"

#include <QJSValue>
#include <QString>
#include <QVariantMap>

class QObject;

namespace baander::desktop {

/** The JavaScript value of `json` in the engine of `object`. */
QJSValue scriptOf(const QObject *object, const client::Json &json);
/** A failure as a sentence to show, with the time the server asks to wait. */
QString failureText(const client::Json &failure);
/** The parameters of a named operation. */
client::Json parametersToCore(const QVariantMap &parameters);

} // namespace baander::desktop
