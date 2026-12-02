# Authored DVD fixture

[generate.sh](generate.sh) creates a DVD folder and ISO from original synthetic
colors, text, tones and button artwork. [disc.xml](disc.xml) authors an infinite
menu still with RED TITLE, BLUE TITLE and BLUE SCENE 2 buttons. Each title contains
eight seconds of PAL 720×576 video, two AC3 tone tracks labeled English and German, and chapter
requests at zero and four seconds. Encoded chapter boundaries follow MPEG keyframes.
The BLUE SCENE 2 button executes the authored jump to the second chapter of the
blue title. A solid box in each title changes from red to green at four seconds.
The authored menu returns after either title finishes. Each button is drawn
yellow while selected and lime when activated.

A title menu, which the runtime's `menu title` command opens, has three more
buttons in the same positions ([title-buttons.xml](title-buttons.xml)). LONG
TITLE plays title 3: 70 seconds of video that shows its running time, with
chapters at 0, 30 and 60 seconds. Title 3 is longer than 60 seconds, so the
runtime reports it for title playback instead of playing it inline. When it
ends, its post command plays the red title, which returns to the first menu.
RESUME resumes the title from which a menu was called, at the recorded point;
when no title called a menu, navigation stops. TIMED STILL plays title 4, one
second of video followed by a 3-second still, and then returns to the first
menu. Titles 3 and 4 carry the same two audio tracks as titles 1 and 2. Up from
LONG TITLE selects a fourth button that has no area and an auto action: the
selection itself activates it and plays the red title, which returns to the
first menu.

Install Bash, coreutils, FFmpeg with `drawtext`, ImageMagick, dvdauthor (including
spumux), and genisoimage. Run the generator from the repository root.

```bash
fixture_parent=$(mktemp -d)
tests/Fixtures/DiscMenus/dvd/generate.sh "$fixture_parent/dvd"
```

Choose an absolute path outside the repository with an existing parent directory.
The script creates `folder/VIDEO_TS/`, `authored-dvd.iso`, intermediate
assets, `generation.log`, and `SHA256SUMS` there. It refuses to overwrite an existing
output directory. Remove the caller's scratch directory when finished.

Open `folder/` or `authored-dvd.iso` with the navigation runtime under test. Down
moves the highlight from RED TITLE to BLUE TITLE. Activation starts the blue title.
A second Down selects BLUE SCENE 2. Activation starts its second chapter with the
green marker visible. The browser check requires that marker within three seconds,
so playing from the first chapter cannot satisfy the check. [Browser checks](../browser/README.md)
