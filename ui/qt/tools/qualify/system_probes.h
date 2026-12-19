#pragma once

#include "qualify.h"

#include <QProcessEnvironment>
#include <QString>
#include <QStringList>

namespace baander::qualify {

/** The real probes used on the TV box; each skips cleanly when its hardware is absent. */
QualificationProbeSet systemProbeSet();

/**
 * Describes the KWin output state reported by `kscreen-doctor -o`, including mode and
 * HDR state when the tool reports it. `hdrActive` is set true only when an HDR line
 * reports it enabled.
 */
QString describeKwinOutputState(const QString &kscreenDoctorOutput, bool *hdrActive = nullptr);

/** Pure kiosk inspection over an environment and running process names, for the box session probe. */
KioskObservation inspectKiosk(const QProcessEnvironment &environment, const QStringList &processNames);

/** Reads process names from /proc for the kiosk probe. */
QStringList readProcessNames();

} // namespace baander::qualify
