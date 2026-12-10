# citisense-frelean

A separate copy of the CitiSense projects. Nothing here changes the original
repositories or the original database.

| Folder | Copied from | Commit |
| --- | --- | --- |
| `CITISENSE/` (admin website) | `jhoncarl0/CITISENSE` | `f6f40e3` |
| `citisense-mobile/` (Flutter app + `api/`) | `DruvisIII/citisense-mobile` | `172969f` |

Files were copied as-is (without the originals' git history). The only change:
`citisense-mobile/lib/api_config.dart` no longer points to the original API
(`citisense-api-production.up.railway.app`), because that API writes to the
original database. Set `newApiUrl` there to this copy's own API address.

## Keeping it separate from the originals

1. **Database** – create a new MySQL database (e.g. a new Railway MySQL service),
   then copy the data with `tools/copy_database.sh`. It only *reads* the
   original database (`mysqldump --single-transaction`) and refuses to run if
   the target is the original.
2. **New services** – deploy `CITISENSE/` and `citisense-mobile/api/` as *new*
   services (new Railway project), never by re-pointing the existing ones.
   Give them the NEW database's `DB_HOST`, `DB_PORT`, `DB_USER`,
   `DB_PASSWORD`, `DB_NAME`.
3. **Other variables** – set for the new services: `CS_API_URL`,
   `CS_MEDIA_FALLBACK_URL`, `ANNOUNCEMENT_MEDIA_BASE_URL` (pointing at the NEW
   services), `PUSH_DISPATCH_SECRET`, `ROBOFLOW_API_KEY`, mail variables
   (see `citisense-mobile/README.md`).
4. **Uploads** – pictures already uploaded to the original servers' volumes
   are not in git; copy them into the new services' upload volume if needed.
5. **Firebase** – the app still uses Firebase project `citisense-7d9f3`
   (`lib/firebase_options.dart`, `android/app/google-services.json`). Pushes
   from the copy would reach the same Firebase project. For full separation
   create a new Firebase project and run `flutterfire configure`, and change
   the Android `applicationId` so the copy installs next to the original app.
