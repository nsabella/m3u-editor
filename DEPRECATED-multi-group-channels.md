# DEPRECATED — multi-group channels + per-group sort

**Status: deprecated.** This branch (`feature/group-sort`) and its ancestors/siblings are kept for
reference only. The feature is **not** in `develop` and is **not** intended to be merged into
`develop` or `master`.

Branch lineage:

| Branch | Tip | Notes |
| --- | --- | --- |
| `feature/multi_group` | `1f27a2440` (2026-08-10) | Original prototype; ancestor of `feature/group-sort`. 41 commits not on `develop`. |
| `feature/group-sort` | `0ccb4ebed` (2026-11-06) | Main development branch for the feature. |
| `group-sort-backup` | `ff1712da2` (2026-11-05) | Snapshot of the branch before the Nov 2026 rework. |

History: developed on `feature/multi_group` in Aug 2026, reworked on `feature/group-sort` in
Oct–Nov 2026. The environment ran `feature/group-sort` briefly in Nov 2026, then returned to
`master`/`develop`. This file replaces the agent memory that used to describe the design, so it
survives as long as the branch does.

## Core design

A channel/series/VOD item can live in multiple custom groups, each with its own sort position, via a
nullable `decimal(10,4) sort` column on the `taggables` pivot:

- `2026_07_30_000001_add_sort_to_taggables_table.php`
- `2026_07_30_000002_backfill_taggables_sort_from_pivot.php` — backfill joins through
  `custom_playlists.uuid`; `-category` type suffix for Series.

## Key pieces

- `Channel` / `Series` override Spatie `tags()` with `withPivot('sort')->ordered()` (Spatie does not
  hydrate pivot sort by default).
- Trait `app/Filament/Resources/CustomPlaylists/RelationManagers/Concerns/ReordersCustomPlaylistPivotSort.php`
  — drag-reorder on a group tab writes per-group `taggables.sort` (slot-preserving); the "All" tab
  keeps the pivot reorder.
- All three RelationManagers (Channels / Series / Vod): multi-select "add to group/category" (one job
  per group, append-not-replace) + "remove from group/category" bulk actions;
  `getActiveGroupTagId()` maps the active tab → tag id.
- Jobs: `AddItemsToCustomPlaylistChunk` gained a `mode` param — `'original'` replaces tags,
  `'select'` / `'create'` append via `insertOrIgnore`, preserving user groups + sort. Same branching
  in `AutoSyncGroupsToCustomPlaylist` (which also clears the EPG cache).
- Output: `PlaylistGenerateController::buildSortedEmissionList()` — one emission entry per
  (channel, tag), sorted by `taggables.sort` → pivot `ccp_sort` → channel sort; EXTINF logic
  extracted to `emitChannelOutput()`; multi-group channels share one channel number across entries.
  `XtreamApiController` uses the same list; `category_ids` lists all tag ids.

## Trade-offs

- Replaces `cursor()` streaming with `->get()` (~10–20 MB for 10k channels) in both output paths and
  holds the full entries array in memory.
- `getActiveGroupTagId()` is per-channel-query heavy.

## Tests and docs

- `tests/Feature/MultiGroupEdgeCasesTest.php`
- `tests/Feature/MultiGroupM3uOutputTest.php`
- `tests/Feature/MultiGroupPerGroupSortTest.php`
- `tests/Unit/MultiGroupChannelTest.php`
- `docs/multi-group-channels.md` — design doc on this branch.

Known test gotcha: the branch's blanket `Event::fake()` in `AutoSyncGroupsToCustomPlaylistTest`
swallows Spatie `HasSlug` hooks, so `Tag::findOrCreate()` fails `NOT NULL constraint failed:
tags.slug` (26 pre-existing failures). Scope the fake or set the slug explicitly.

## DVR salvage history (kept here because it originated on this branch)

Commit `b3105926f` (2026-11-06) on this branch made `broadcast_failed` salvage partial DVR captures
(transition to `post_processing` with `proxy_network_id` intact, double-salvage guard, plus the
`error_message` clear on success) and wired `DVR_RESTART_WINDOW_SECONDS` / `DVR_STALL_TIMEOUT_SECONDS`.
Only the env half was carried to master (`2d932491c`, `eb5673452`, 2026-11-08); the controller half was
ported to `develop` on 2026-12-31 (commit `33ed5210d`, FORK-marked, with
`tests/Feature/DvrBroadcastFailedSalvageTest.php`). Nothing else from this branch is needed for it.

## If reviving

Treat `develop` as the merge base, not `master`, and re-check: the taggables migrations, the
`tags()` overrides, the pivot-sort trait, the job `mode` branching, and `buildSortedEmissionList()`
against whatever `PlaylistGenerateController` / `XtreamApiController` look like by then.
