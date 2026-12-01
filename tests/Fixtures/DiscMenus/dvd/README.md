# Authored DVD fixture

[generate.sh](generate.sh) creates a DVD folder and ISO from original synthetic
colors, text, tones and button artwork. [disc.xml](disc.xml) authors an infinite
menu still with RED TITLE and BLUE TITLE buttons. Each title contains eight seconds
of PAL 720×576 video, two AC3 tone tracks labeled English and German, and chapter
requests at zero and four seconds. Encoded chapter boundaries follow MPEG keyframes.
The authored menu returns after either title finishes.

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
