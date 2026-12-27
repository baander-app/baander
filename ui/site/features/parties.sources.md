# Watch parties and jams page claim sources

This ledger covers `parties.php`. `WP` is
`docs-book/part-1-operator-guide/media/watch-parties.md`; the wording of buttons and
labels is in `ui/web/src/shared/i18n/locales/en/translation.json` under `party`.

| Page copy | Source and corroboration |
| --- | --- |
| Lead: "The friends you would watch this film with live in three different towns" | Reader framing; no claim about the application |
| Name, summary, description, headline and lead: each member on their own device, in step with the others; play, pause and jumps reach everybody; everybody adds from their own libraries | `WP`, opening, "How It Works" and "The Queue" |
| In step: the ready check and **Start**; the party waits up to 30 seconds once the host has switched on **Wait for everyone** | `WP`, "The Ready Check and Each New Item" and "Wait for Everyone"; off by default in `src/Party/Domain/Model/SyncedPartySessionState.php` |
| In step: while only the host has the controls, another member who pauses or seeks steps out; **Back to the party** returns to the live position | `WP`, "Steering and Shared Control" and "Stepping Out and Back" |
| Jam: one queue, songs and albums from each member's own libraries, heard by the others through the party | `WP`, "The Queue" and "Playing Through the Party" |
| Jam: the recap, and saving the songs of one's own libraries as a playlist | `WP`, "After a Party Ends" |
| Rooms: a name, a permanent link, and direct joining for everybody invited once | `WP`, "Party Rooms" |
| Rooms: guest accounts, created by a super administrator with an end | `WP`, "Guest Accounts" |
| Guide steps | `WP`, opening, "Invitations", "Requests to Join", "The Ready Check and Each New Item" and "Steering and Shared Control"; `ui/web/src/features/party/hooks/use-party-item-actions.ts`, `components/PartyInvite.tsx`, `components/PartyReadyCheck.tsx`, `components/PartyHostControls.tsx` |
| Limit: ten people, each with an account or a guest account | `WP`, "Creating a Session" (`maxMembers` defaults to 10; the web app sends no limit, `ui/web/src/features/party/services/party-entry.ts`), "Notes" and "Guest Accounts" |
| Limit: a conversion for each person, four at once by default, a fifth refused; about two on the reference computer without a graphics card | `WP`, "Playing Through the Party" (`party.max_transcode_slots`, default 4); `docs-book/part-1-operator-guide/getting-started/system-requirements.md`, "Reference margins at the default slots" |
| Limit: no chat and no voice | `WP`, "Notes" |
| Limit: within half a second of the others 0.5 to 3.9 seconds after joining, in Chromium and Firefox against a development server; the internet, Safari and iOS not measured | `WP`, "Sync Accuracy" |
| Limit: a new installation answers only on its own host | `docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md`, opening and "Which address to use" |
| Pictures, alternative texts and captions | [Capture records](captures.json). The film in them is Big Buck Bunny, (c) 2008 Blender Foundation, CC BY 3.0; `THIRD_PARTY.md` lists it |

The page computes no figure of its own.
