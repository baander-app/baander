# Equalizer output qualification

On 2026-11-29, the signed-in application routed silent local PCM through two
physical audio interfaces and restored their assigned corrections. The run used
Chrome for Testing 156.0.8078.4 (`channel: chromium`, headless) on Linux
7.3.4-1-default x86_64, with a fresh disposable persistent browser profile. The
application source revision was `354102f035967d173bd567fcb4fc17861d83637f`.
The [recorded observations](equalizer-qualification-data.json) contain the native
AudioContext state, profile revision, preamp gain and uncorked PipeWire sink for
each checkpoint.

The browser received speaker-selection and microphone permissions for the preview
origin. No microphone stream was opened or recorded. The test clicked
**Available audio outputs** and **Use selected audio output**, using identifiers
from the browser's real `enumerateDevices()` result. Authentication, profile saves
and output assignments reached the isolated application's API. Only track bytes
were replaced, with a silent WAV, so no test tone or music was played aloud.

| Checkpoint | Assigned correction | Native preamp | Observed PipeWire route |
| --- | --- | --- | --- |
| Select HyperX Cloud Jet Analog Stereo and assign | USB profile, revision 1 | −3 dB, linear gain about 0.7079 | Physical USB sink 52 |
| Select Navi 48 HDMI/DP output for DELL U2518D and assign | HDMI profile, revision 1 | −9 dB, linear gain about 0.3548 | Physical HDMI sink 7956 |
| Return to USB, then HDMI | Each output restores its profile | −3 dB, then −9 dB | Sink 52, then sink 7956 |
| Reload while HDMI is selected | HDMI profile restores without another output choice | −9 dB | Sink 7956 |
| Select USB and HDMI after reload | Each saved assignment still restores | −3 dB, then −9 dB | Sink 52, then sink 7956 |
| Use two manually named outputs in an ungranted browser context | Each manual choice restores its own profile | −3 dB, then −9 dB | Default route remains sink 52 |
| Return to manual headphones and reload | Manual headphone profile restores | −3 dB | Default route remains sink 52 |

The run passed all 11 checkpoints. It left the operating system's default sink,
output volumes and mute settings unchanged. Closing both contexts left no
PipeWire input streams from the run. The fixture cleanup reported zero surviving
users or access tokens, and the disposable browser profile was removed.

A separate run with Chromium's lightweight headless shell exposed a useful
boundary: its output identifiers rotated across page reloads, including with a
persistent profile directory. The application refused to associate those new
identifiers by their unchanged labels. Explicitly choosing each real device and
using **Replace saved output identity** restored the correction while preserving
the assignment's public ID and output key. That run also confirmed the physical
USB and HDMI routes. Full Chrome kept the identifiers stable and supplied the
automatic-restoration result above. The headless shell is therefore unsuitable as
evidence of stable physical identifiers.

These observations establish routing to the named operating-system audio
interfaces and application of the saved processing state. They do not establish
an acoustic headphone or speaker response, audible transition quality, or
physical cable unplug/replug behavior. Those observations remain separate from
this route qualification.
