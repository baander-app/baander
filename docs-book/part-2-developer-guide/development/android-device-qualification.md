# Android Device Qualification

Emulators have no hardware decoder, no HDR screen, no receiver and no radio that sleeps in a
pocket, so the instrumented tests cannot show that the [Android app](native-client.md#the-android-app)
works on real hardware. This page has the checks that a person makes by hand. All of them are made on one
phone and one Android TV before the first public APK, and again on a device where somebody
reports a problem that the emulator does not show.

No device has been checked yet. The [results](#results) are empty until then.

## Before you begin

1. **Build both variants** from the commit to be checked. The debug build has the page that
   measures the device, and only the release build is what people will install.

   ```bash
   cd ui/android
   ./gradlew :app:assembleDebug :app:assembleRelease
   ```

   Sign the release build as the [app's README](../../../ui/android/README.md#build-and-test)
   describes. Android keeps the two apart by their keys, so remove one before you install the
   other.
2. **Choose the server.** Use one with your own library, in the network of the device, and for
   the checks on the way one that the phone also reaches from outside. The app changes your play
   history and your progress in films. It never writes to the media.
3. **Have these at hand:** wired or Bluetooth headphones, a second device with Bånder signed in to
   the same account, a gapless album, a song of high resolution, a film in HDR, a film with
   surround sound, one with subtitles as pictures (PGS), and for the TV a receiver or soundbar.

A check passes when what stands under "Passes when" is what you saw or heard. Write down anything
else, also when the check passes.

## Measure the device

Install the debug build, open "Bånder diagnostics", sign in and press **Measure**. The figures
also go to the log:

```bash
adb logcat -s Baander
```

| Figure | Passes when | Otherwise |
|---|---|---|
| Signatures | They come from secure hardware, and a press of pause while 50 covers load is not felt as late | Every request carries a signature. A device that is too slow needs another design of the key, because a key in a file is ruled out |
| Pause while covers load | It takes effect at once to the ear | ExoPlayer moves to a thread of its own |
| Hash of a PIN | The picker on the TV answers within about a second | The cost is the client core's; report it |

## Phone

| # | Check | Passes when |
|---|---|---|
| P1 | Install the APK, find the server, sign in and play a song, without help from this page | Nothing had to be looked up |
| P2 | Tap a song in a list, five times with different songs | Each starts within 200 ms to the ear |
| P3 | Play an album for an hour with the screen off and the phone in a pocket | The music never stops |
| P4 | Play the gapless album | No gap and no click between two songs |
| P5 | Go through a tunnel, or switch to flight mode for two minutes, with the screen off. Pull the headphones out meanwhile | Nothing plays from the loudspeaker when the connection is back |
| P6 | The same without pulling the headphones | The music goes on by itself |
| P7 | Take a call of more than ten minutes while music plays | It pauses for the call and goes on afterwards |
| P8 | Walk out of the Wi-Fi while a song plays | The song goes on over mobile data, within the limit of the settings |
| P9 | Control the music from the lock screen, from the headphones and from a watch | Play, pause, next and previous work, and the cover is there |
| P10 | Play a film from the library in full screen, turn the phone, leave the app and come back | It keeps its position, pauses when the app is left, and is not warm to the touch from decoding in software |
| P11 | Play the HDR film | The picture is brighter than the page around it and its colors are right |
| P12 | Play the film with PGS subtitles, and one with a subtitle file | Both are readable and in time |
| P13 | Send the film to the TV, lock the phone, and answer the question on the TV | The film starts there, and the phone controls it |
| P14 | Send a film from another device to the phone while it is in a pocket | What the phone did, with the time it took |
| P15 | Restart the phone and press play in Android's media controls | The last song goes on where it stood |
| P16 | Turn TalkBack on, find an album, play it, open what plays and move the position | Each control says what it is and what state it is in, in an order that makes sense, and nothing is read twice |
| P17 | Connect a keyboard and do the same without touching the phone | You always see where the focus is, and it comes back to where you were |

## TV

| # | Check | Passes when |
|---|---|---|
| T1 | Install the APK with `adb`, find the server, and sign in with the code from the phone, without help from this page | Nothing had to be looked up |
| T2 | Go through every page with the remote alone | You always see where the focus is, and Back leads to where you were |
| T3 | Start a film | It plays within 10 seconds |
| T4 | Play a film with 23.976 pictures a second and look at a slow pan | It does not stutter. The TV may turn dark for a moment before |
| T5 | Play the HDR film | The TV says that it receives HDR |
| T6 | Play the film with surround sound | The receiver names the format of the file, such as Dolby Digital |
| T7 | Change the sound track and the subtitles, and jump ten times | Picture and sound stay together |
| T8 | Press Home during a film, and open the app again | The film's page is there with Resume |
| T9 | Press Home during music | The music goes on, and Android's own control pauses it |
| T10 | Switch the TV off with its power button during a film, and on again an hour later | The film has ended at that place, and the app asks who is listening |
| T11 | Reach a server whose certificate comes from an authority that you installed on the TV yourself | It connects, or the page says why the certificate is refused |
| T12 | Leave a film paused for ten minutes | The TV's screen saver appears |
| T13 | As a member with a PIN press Home, use another app for ten minutes, switch the TV off and on, and open the app | It asks who is listening, and no page of the member can be seen, not even for a moment |
| T14 | Turn TalkBack on and choose a member, find a film and play it | As P16, with the remote |

## Results

| Date | Device, chip and Android version | Commit | Signatures (median, 95 %) | Not passed | Notes |
|---|---|---|---|---|---|

A check that fails becomes a test where the emulator can show the fault, and otherwise an entry in
the [roadmap](../../../ROADMAP.md#native-android-client) with the device's name.
