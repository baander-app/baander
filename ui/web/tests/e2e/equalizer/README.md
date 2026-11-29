# Signed-in equalizer qualification

Run these specs against the managed preview with `E2E_BASE_URL` set explicitly.
The existing fixture executor owns account creation and cleanup; serialize the
suite with other database fixture runs. Each installation signs in through the
real login form and gets its own browser storage. Authentication, audio-preference writes, profile and assignment writes, and live
delivery reach the application. Layout-preference PUTs receive local acknowledgments,
following the existing playback-destination fixture: restoring account playback
can cause unrelated layout edits in several installations, and their version
conflicts would otherwise block the EQ controls. Layout reads remain real. No
audio-preference or saved-profile operation is mocked.

The profile test sets the initial working chain through its existing store action,
then uses the real create, select and save controls. An editor saves the chain, a
second installation assigns it to headphones, and a third assigns another profile
to speakers. Its graph observer reads native filter nodes from the existing AudioProcessor through Vite source imports.
It checks the applied revision before comparing the response, with the receiver's
EQ page closed, and waits for the third installation to process that same revision
before checking that its correction stayed unchanged. The receiver then reloads
and restores its assigned correction. This is coefficient evidence, not an
acoustic measurement. Only the receiving headphone installation is required to
play in this test.

The output test covers two manually named outputs on the browser's default route,
reload restoration and account-wide visibility. The signed-in recovery test
defers the offer with **Later**, reloads, interrupts an upload and retries after
another reload. Separate IndexedDB cases cover competing tab claims and account
ownership. The exchange test uses the checked-in AutoEq Focal Clear fixture,
compares the active native graph with a browser-native reference built directly
from the source text, round-trips Bånder JSON and rejects unsupported text without
writing a profile. The reference allows 0.05 dB for the source shelves’ explicit
Q of 0.70 versus native Butterworth shelves.

The generated-client case uses real signed-in installations to create and update
a shared profile, manage separate output assignments and reject another account’s
read and write attempts. These calls exercise the checked-in generated client
through the application’s authenticated HTTP transport.

These automated cases do not establish physical headphone/speaker routing. A
separate [recorded hardware run](../../../../../docs-book/part-2-developer-guide/testing/equalizer-qualification.md)
checked real USB and HDMI routing, assigned corrections and reload restoration.
Acoustic output and physical cable reconnection remain separate checks.
