# citisense-frelean

A separate, independent copy of the CitiSense projects. Nothing here changes
the original repositories, the original Railway services or the original
database.

| Folder | What it is | Copied from | Commit |
| --- | --- | --- | --- |
| `CITISENSE/` | admin website (PHP) | `jhoncarl0/CITISENSE` | `f6f40e3` |
| `citisense-mobile/` | Flutter app | `DruvisIII/citisense-mobile` | `172969f` |
| `citisense-mobile/api/` | the app's PHP API | (same) | |
| `tools/db-copy/` | one-time database copy (Railway service) | new | |

Files were copied as-is, without the originals' git history.

**To deploy the copy, follow [RAILWAY_SETUP.md](RAILWAY_SETUP.md).**

## What differs from the originals

Only what keeps the copy separate and deployable:

* `citisense-mobile/lib/api_config.dart` — no longer points to the original
  API (`citisense-api-production.up.railway.app`, which writes to the
  original database). Set the new API address there, or pass
  `--dart-define=API_URL=…` when building.
* `CITISENSE/` and `citisense-mobile/api/` each have a `Dockerfile`,
  `docker/` (Apache + PHP settings) and `railway.json`, so each deploys as its
  own Railway service (PHP 8.3, Apache, uploads on a volume at
  `/app/uploads`, redeploys only when its own folder changes).
* `media_import.php` in both PHP services — a one-time importer for the
  pictures stored on the original servers' volumes. Switched off unless
  `MEDIA_IMPORT_SOURCE_URL` and `MEDIA_IMPORT_KEY` are set.
* `tools/push-dispatcher/` — a small always-on service that calls the copy
  API's `push_dispatch.php` every 15 seconds, so push notifications go out
  (RAILWAY_SETUP.md step 7.3). The copy has its own Firebase project
  (`citisense-frelean`) and Android app ID (`com.citisense.frelean`).
* `tools/db-copy/` — reads the original database once (read-only snapshot),
  loads it into the new database, verifies every table/row/index/key/view/
  trigger/routine, and refuses to write to the original server.

## Still shared with the originals (by design, until you change it)

* Third-party accounts whose keys you choose to reuse (Roboflow, email).
  Reusing them changes nothing in the originals but shares their quotas.

## Running locally (XAMPP)

Unchanged from the originals: see `citisense-mobile/README.md` and
`CITISENSE/REDESIGN_NOTES.md`. Use a separate local database name, not the
original's.
