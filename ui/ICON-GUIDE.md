# Icon guide

This guide assigns one icon to each concept in the Bånder frontend and, more importantly, says **when** to use icons at all.

**Icon library:** [Lucide React](https://lucide.dev/icons/)

---

## When to use icons

**The word is the label. An icon has to earn its place.** An icon beside a word that says the same slows the eye down, and one that stands in ten places means nothing in any of them. Without a reason from this list there is no icon:

1. **It is the label.** There is no room for a word, and everybody knows the symbol: play, pause, close, search, volume, the icon rail. Such a control has a name for screen readers and a tooltip.
2. **It says what the words do not.** A state, such as playing, failed or locked. Or the kind of a thing in a list that mixes kinds, such as a search over songs, films and books.
3. **It stands in for a missing picture**, as on a cover that a record does not have.

| Context | Icons? |
|---------|--------|
| Tabs, segmented controls | Words, or icons where only those fit, never both |
| Buttons with a word | No, also not for the main action of a page |
| Sidebar, navigation, settings | No. The icon rail is the one place where these entries are icons |
| Menus | No. When an action needs one, all entries of its group get one, so in practice only a group of common actions such as copy and share |
| Headings, labels, facts, lists of one kind | No |
| Empty states, messages, dialogs | No. The sentence says it |
| Player, reader, viewer controls, close | Yes, alone |
| States | Yes, one, and the state is also in words or in the name |

Marks that belong to a control are no icons in this sense: the chevron of a list that opens, the arrow of a column that is sorted, the chevron that leads back, a check mark on the chosen entry, a spinner, a drag handle.

### Rules

1. **One icon, one meaning.** The note means music, so it does not mean songs, the current song or an empty queue as well. Look up the concept in Assigned icons before importing a Lucide icon.
2. **One meaning, one icon.** If "favorites" uses `Star` somewhere, it uses `Star` everywhere.
3. **No icon that needs an explanation.** When no symbol clearly means the thing, a word does.
4. **Count them.** When a view shows the same icon on every row, or more than a few beside words, take them away and look again. Something that has to stand out does so by its place, its weight or its color.
5. **Import from `lucide-react` directly.** No wrapper components. The Android app draws the same icons from the names listed in `ui/android/scripts/generate-lucide-icons.mjs`.

These follow Apple's Human Interface Guidelines: icons in menus sparingly, none without a clear meaning, and in a group for all entries or for none.

---

## Sidebar icons

The sidebar shows words. Its icons appear in the rail alone, where there is no room for a word, and in the row that chooses the kind of media. The two stand together in the rail, so no two of them are the same within one kind of media.

The defaults stand in `ui/web/src/features/layout/schemas/`, in `packages/baander-client-core/src/settings/sidebar.cpp` and in `src/UserPreference/Infrastructure/SidebarConfigAdapter.php`. An account that saved its sidebar keeps the keys of that day, so the icon of a known entry follows from its id.

| Kind of media | Icon |
|---|---|
| Music | `Music` |
| Movies | `Film` |
| TV | `Tv` |
| Podcasts | `Podcast` |
| Audiobooks | `BookHeadphones` |
| Concerts | `Mic2` |
| Reading | `BookOpen` |

| Entry | Icon |
|---|---|
| Home | `Home` |
| Browse | `Compass` |
| Everything of one kind: movies, shows, titles, audiobooks | `LayoutGrid` |
| Albums | `Disc` |
| Songs | `AudioLines` |
| Artists, people, authors | `UserRound` |
| Directors | `Clapperboard` |
| Genres | `Tag` |
| Playlists | `ListMusic` |
| Collections | `Library` |
| Series | `Layers` |
| Books | `Book` |
| Favorites | `Star` |
| Bookmarks | `Bookmark` |
| Recently watched | `Clock` |
| Radio | `Radio` |
| Party rooms | `Users` |
| Downloads | `Download` |
| A library of its own | `Folder` |
| Settings | `Settings` |
| Administration | `Shield` |
| Notifications | `Bell` |

---

## Assigned icons

Each concept below has one icon. Use it where the rules above allow an icon at all.

### Playback controls (compact chrome, always icon-only)

| Concept | Import |
|---------|--------|
| Play | `Play` |
| Pause | `Pause` |
| Skip next | `SkipForward` |
| Skip previous | `SkipBack` |
| Shuffle | `Shuffle` |
| Repeat | `Repeat` |
| Repeat one song | `Repeat1` |
| Back 10 seconds | `RotateCcw` |
| Forward 10 seconds | `RotateCw` |
| Back 15 seconds in a book or an episode, with the number inside | `RotateCcw` |
| Forward 30 seconds in a book or an episode, with the number inside | `RotateCw` |
| Speed of a book or an episode | `Gauge` |
| Slower | `Minus` |
| Faster | `Plus` |
| Chapters | `TableOfContents` |
| Sleep timer | `Moon` |
| Back to the queue of music | `ListMusic` |
| Stop (radio) | `Square` |
| Volume (on) | `Volume2` |
| Volume (muted) | `VolumeX` |

### Core actions (buttons without a word)

| Concept | Import |
|---------|--------|
| Add / create | `Plus` |
| Delete / remove | `Trash2` |
| Edit | `Pencil` |
| Favorite / star | `Star` |
| Copy text | `Copy` |
| Play item | `Play` |

### Status indicators (inline badges, not menu items)

| Concept | Import |
|---------|--------|
| Success | `CheckCircle2` |
| Failure | `XCircle` |
| Warning | `AlertTriangle` |
| Loading (inline) | `Loader2` |
| Loading (area) | `Loader` |

### UI primitives (shared components only)

| Concept | Import | Notes |
|---------|--------|-------|
| Close | `X` | Not `XIcon` in feature code |
| Search | `Search` | Not `SearchIcon` in feature code |
| Check / selected | `Check` | Not `CheckIcon` in feature code |
| Chevron (right) | `ChevronRight` | Not `ChevronRightIcon` in feature code |
| Chevron (down) | `ChevronDown` | |
| Chevron (left) | `ChevronLeft` | |
| Sort toggle | `ArrowUpDown` | `sort-select.tsx` |
| Drag handle | `GripVertical` | DnD sortable, and the songs of a playlist in the Android app |

> **Do not use `SearchIcon`, `CheckIcon`, `XIcon`, or `ChevronRightIcon` in feature code.**
> Those `*Icon` aliases exist only inside the shadcn/ui primitives, where they avoid name collisions.

### Other assigned icons

| Concept | Import | Context |
|---------|--------|---------|
| Download | `Download` | Lyrics export |
| Undo | `Undo2` | Preference history |
| Back / navigate | `ArrowLeft` | Admin to app |
| Device | `Monitor` | Device management |
| Camera | `Camera` | Cover upload |
| A cover that is missing | the icon of its kind of media | Cards, lists and the player |
| Queue | `ListMusic` | Player bar |
| Bookmark | `Bookmark` | Reader. Filled once the page has one |
| Lyrics | `FileText` | Player bar |
| Sound and subtitles | `Captions` | Video player of the Android app |
| Quality | `Settings` | Video player of the Android app |
| From the full screen to the page | `Smartphone` | Video player of the Android app |
| Show password | `Eye` | Password field of the Android app |
| Server | `Server` | List of servers in the Android app |
| No connection | `WifiOff` | Notices of the Android app |
| Fullscreen | `Maximize2` | Lyrics overlay |
| Equalizer | `SlidersHorizontal` | Not for customizing something |
| Panel with pages, bookmarks and search | `PanelRight` | Reader |
| View (pages, size and paper) | `Settings2` | Reader. Not for the settings of the application |
| Back to the page before a jump | `Undo2` | Reader |
| Exit fullscreen | `Minimize` | Lyrics overlay |
| Missing image | `ImageOff` | Fallback |
| Admin overflow | `MoreHorizontal` | Users page |

---

## Adding an icon assignment

1. If the concept is already in this guide, reuse its icon.
2. For a sidebar item, add the key to `icons.ts` and record it in this guide.
3. For a concept that is truly new, add it to the right table above, and to `icons.ts` if the rail uses it.
4. For the Android app, add the Lucide name to `ui/android/scripts/generate-lucide-icons.mjs` and run the script.
