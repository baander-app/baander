#include "system_probes.h"
#include "system_probe_factories.h"

namespace baander::qualify {

QualificationProbeSet systemProbeSet()
{
    QualificationProbeSet probes;
    probes.hdr = makeSystemHdrProbe();
    probes.decode = makeSystemDecodeProbe();
    probes.passthrough = makeSystemPassthroughProbe();
    probes.bitPerfect = makeSystemBitPerfectProbe();
    probes.cec = makeSystemCecProbe();
    probes.gamepad = makeSystemGamepadProbe();
    probes.tpm = makeSystemTpmProbe();
    probes.kiosk = makeSystemKioskProbe();
    return probes;
}

} // namespace baander::qualify
