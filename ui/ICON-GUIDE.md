# Icon guide

This guide assigns one icon to each concept in the Bånder frontend and, more importantly, says **when** to use icons at all.

**Icon library:** [Lucide React](https://lucide.dev/icons/)

---

## When to use icons

**Icons are a visual highlight tool, not a decoration tool.** They help the eye land on the most important options in a menu, and overusing them defeats that purpose.

| Context | Icons? | Why |
|---------|--------|-----|
| Overlay menus (dropdown, context menu) | Yes, up to 3 | Overlays are scanned quickly; icons anchor the eye to key actions |
| Compact chrome (player bar, panel tabs) | Yes | Space is limited, so icons stand in for labels |
| Static menus (sidebar, admin nav) | No, text labels | Space is available, and text is easier to scan at rest. Use icons, if at all, on at most 3 items; a destructive action's icon counts toward the 3 |
| Buttons with text | Generally no | The label already says what the button does; an icon adds noise |
| Standalone icon buttons (no label) | Yes | The icon is the label, as on the play/pause, close, and volume buttons |

### Rules

1. **At most 3 icons per menu.** If everything is highlighted, nothing is. A destructive action's icon takes one of the 3 slots.
2. **One concept, one icon.** If "favorites" uses `Star` somewhere, it uses `Star` everywhere.
3. **Overlay menus:** use icons for destructive, primary, or disambiguating actions.
4. **Static menus:** prefer text labels. Add icons only where space is genuinely scarce.
5. **Look up the concept in Assigned icons below** before importing a new Lucide icon; it may already have one.
6. **Import from `lucide-react` directly.** No wrapper components. The Android app draws the same icons from the names listed in `ui/android/scripts/generate-lucide-icons.mjs`.

---

## Sidebar icons

The sidebar schemas name icons by string keys, which `src/features/layout/schemas/icons.ts` maps to components. The sidebar is a **static menu**, so it uses icons sparingly: mainly to tell media types apart in the sidebar selector and to mark the current context's home.

### Current key mapping

| Key | Component | Semantic meaning |
|-----|-----------|-----------------|
| `home` | `Home` | Section home / landing |
| `_disc` | `Disc` | Browse / media library root (fallback) |
| `radio` | `Radio` | Radio / live stream |
| `star` | `Star` | Favorites |
| `sparkles` | `Sparkles` | AI recommendations |

Only these sidebar icons should carry visual weight. The other keys in `icons.ts` exist so the schemas are complete; they are not a mandate to give every sidebar row an icon.

### Known inconsistencies (not yet fixed)

- `list-music` marks watchlists, shelves, and subscriptions outside music. A generic list icon would be more accurate, but the fix is low priority because sidebar items are text-first.
- `mic-2` marks directors and authors, who are creators, but `Mic2` reads as "performer".
- `_disc` is the default fallback for every media type, so Movies, Concerts, and TV Shows have no icon of their own.

---

## Assigned icons

Each concept below has one icon. Use it where an icon is warranted (overlay menu, compact chrome, standalone button).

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

### Core actions (overlay menus, up to 3 per menu)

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
| Refresh | `RefreshCw` | Admin pages |
| Download | `Download` | Lyrics export |
| External link | `ExternalLink` | External URLs |
| Undo | `Undo2` | Preference history |
| Back / navigate | `ArrowLeft` | Admin to app |
| Notifications | `Bell` | Bell icon |
| Device | `Monitor` | Device management |
| Lock | `Lock` | Protection metadata |
| Camera | `Camera` | Cover upload |
| Info | `Info` | Context panel tab |
| Playlist/queue | `ListMusic` | Context panel tab |
| Lyrics | `FileText` | Context panel tab |
| Sound and subtitles | `Captions` | Video player of the Android app |
| Quality | `Settings` | Video player of the Android app |
| From the full screen to the page | `Smartphone` | Video player of the Android app |
| Show password | `Eye` | Password field of the Android app |
| Server | `Server` | List of servers in the Android app |
| No connection | `WifiOff` | Notices of the Android app |
| Fullscreen | `Maximize2` | Lyrics overlay |
| Settings | `Settings` | Sidebar footer where only icons fit |
| Administration | `Shield` | Sidebar footer where only icons fit |
| Equalizer | `SlidersHorizontal` | Not for customizing something |
| Party, party rooms | `Users` | Party chip, sidebar |
| Downloads | `Download` | Sidebar of the Qt client |
| TV series | `Tv` | Media type. TV mode has no icon of its own |
| Audiobooks | `BookHeadphones` | Media type, and an audiobook without a cover |
| Reading (magazines and newspapers) | `BookOpen` | Media type, and an issue without a cover |
| Bookmark | `Bookmark` | Reader and sidebar schema. Filled once the page has one |
| Panel with pages, bookmarks and search | `PanelRight` | Reader |
| View (pages, size and paper) | `Settings2` | Reader. Not for the settings of the application |
| Back to the page before a jump | `Undo2` | Reader |
| Exit fullscreen | `Minimize` | Lyrics overlay |
| Missing image | `ImageOff` | Fallback |
| Globe | `Globe` | Country picker |
| Grid view | `LayoutGrid` | View mode switcher |
| List view | `List` | View mode switcher |
| Admin diagnostics | `Stethoscope` | Quick actions |
| Admin CPU/processing | `Cpu` | Transcode page |
| Admin database | `Database` | Metadata page |
| Admin security | `ShieldAlert` | Users page |
| Admin user config | `UserCog` | Users page |
| Admin API key | `KeyRound` | Users page |
| Admin overflow | `MoreHorizontal` | Users page |
| Admin activity | `Activity` | Activity page |
| Tag / genre | `Tag` | Sidebar schema |
| Trending | `TrendingUp` | Sidebar schema |
| Location | `MapPin` | Sidebar schema |
| Layers / series | `Layers` | Sidebar schema |
| Music note | `Music` | Player bar, song items |
| Podcast | `Podcast` | Media type, sidebar schema, and a show or an episode without a cover |
| Speed | `Gauge` | Player of audiobooks and podcasts, page of a show |
| Film | `Film` | Sidebar schema |
| TV | `Tv` | Sidebar schema |
| Book | `Book` | Sidebar schema |
| Book (open) | `BookOpen` | Sidebar schema |

---

## Adding an icon assignment

1. If the concept is already in this guide, reuse its icon.
2. For a sidebar item, add the key to `icons.ts` and record it in this guide.
3. For an overlay menu, an icon fits, within the limit of 3 per menu.
4. For a static menu, strongly prefer text only: do not add an icon.
5. For a concept that is truly new, add it to the right table above, and to `icons.ts` if the sidebar uses it.
6. For the Android app, add the Lucide name to `ui/android/scripts/generate-lucide-icons.mjs` and run the script.
