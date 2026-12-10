# Deploying the CitiSense copy on Railway (step by step)

This guide puts the copy (admin website + mobile API + its own MySQL
database) in a **brand-new Railway project**. The original project, its
services, its database and its variables are only ever *looked at*, never
changed.

> **Golden rule:** everything you click "New", "Add", "Delete" or "Deploy" on
> in this guide happens in the **new** project (`citisense-frelean`), with
> one exception: step 3.3 adds a temporary `db-copy-temp` service to the
> original project and deletes it again. In the original project you never
> change an existing service, variable, volume or domain. If a step ever asks
> you to, stop.

What you will end up with:

| New Railway service | Built from (this repository) | Address |
| --- | --- | --- |
| `MySQL` | Railway's MySQL template | private only |
| `api` (mobile app's PHP API) | `citisense-mobile/api/` | `https://<api>.up.railway.app` |
| `admin` (admin website) | `CITISENSE/` | `https://<admin>.up.railway.app` |
| `db-copy-temp` (in the ORIGINAL project for a few minutes, then deleted) | `tools/db-copy/` | none |

---

## 0. Before you start

* You need: your Railway account, and GitHub access to
  `DruvisIII/citisense-frelean` (Railway → Account Settings → GitHub, allow
  Railway to see this repository).
* The code is on the branch **`claude/laughing-hopper-5w9btl`** (the
  repository's default branch). Every service below deploys that branch.
* A new project uses your Railway plan's usage like any other project.

---

## 1. Create the new project

1. Railway dashboard → **New** (top right) → **Empty Project**.
2. Click the project name (top left) → **Settings** → rename it to
   `citisense-frelean`.

Do **not** add anything to the original project.

---

## 2. Add the new MySQL database

1. In the new project: **Create** (or right-click the canvas) → **Database**
   → **Add MySQL**.
2. Wait until it shows **Active**. Keep its name `MySQL` (the variables below
   refer to it by that name).

This database is empty for now; step 3 fills it.

---

## 3. Copy the original database into the new one

The original database has only a private address (`mysql.railway.internal`),
which works only inside the original project. So the copy tool runs **once,
as a temporary service inside the original project**: it reads the original
database there (a read-only snapshot; it never writes to it) and sends the
copy to the new database's public address. Then you delete it.

This adds nothing permanent to the original project, and changes none of its
existing services, variables, volumes or domains. The tool also refuses to
write if the target is the original server, or if the target already has
tables (the original does), so mixing up the two addresses cannot harm the
original.

### 3.1 Give the NEW database a temporary public address (new project)

1. Check the project name at the top left says `citisense-frelean`. Then
   **New** project → **MySQL** service → **Settings** → **Networking** →
   **Add Public Access** (older Railway versions call it **TCP Proxy**; enter
   port `3306` if asked).
2. Railway adds a public host and port and creates the variable
   `MYSQL_PUBLIC_URL`.
3. **Variables** tab of the same (new) MySQL: copy `MYSQL_PUBLIC_URL` (host
   ends in `.proxy.rlwy.net`, followed by a port). If it is missing, build it
   from the variables shown there:

   ```
   mysql://<MYSQLUSER>:<MYSQLPASSWORD>@<public host>:<public port>/<MYSQLDATABASE>
   ```

   This is the **TARGET** address. Its host must end in `.proxy.rlwy.net`.

### 3.2 Copy the original's private address (original project, read only)

1. **Original** project → its **MySQL** service → **Variables** → copy
   **`MYSQL_URL`** (host `mysql.railway.internal`). This is the **SOURCE**.
2. Don't change anything on that service.

### 3.3 Run the copy (temporary service in the original project)

1. If the new project has a `db-copy` service from an earlier try, delete it
   there (Settings → Danger → Delete service).
2. **Original** project: **Create** → **GitHub Repo** →
   `DruvisIII/citisense-frelean`. (A first automatic deploy may fail with
   "Set SOURCE_DATABASE_URL"; that is harmless — it stops before connecting.)
3. This new service's **Settings** (only this service):
   * **Service name**: `db-copy-temp`
   * **Source → Branch**: `claude/laughing-hopper-5w9btl` (skip if the list
     doesn't load: it is the default branch)
   * **Source → Root Directory**: `/tools/db-copy`
   * **Config-as-code → Railway Config File**: `/tools/db-copy/railway.json`
   * **Deploy → Restart Policy**: **Never**
4. Its **Variables** tab → **Raw Editor** (this service only, not shared
   variables), paste both values as plain text:

   ```
   SOURCE_DATABASE_URL=<original MYSQL_URL from 3.2, host mysql.railway.internal>
   TARGET_DATABASE_URL=<new database address from 3.1, host ...proxy.rlwy.net>
   ```
5. **Deploy** → **Deployments → View logs**. Wait for:

   ```
   [db-copy] All N rows and every table, index, key, view, trigger and routine match.
   [db-copy] DONE. The new database is a complete, separate copy. The original was only read.
   ```

   If you see `ERROR`, nothing was written to the original. Read the
   message, fix the variable it names, redeploy.
6. **Delete `db-copy-temp`** from the original project (Settings → Danger →
   Delete service). The original project is now exactly as before.
7. In the **new** project, remove the MySQL's public access again
   (Settings → Networking). The copied services use the private address
   `mysql.railway.internal`, so nothing needs it after the copy.

What the copy changes **in the new database only**: it empties
`user_device_tokens` (phones of the original app's residents — both apps use
the same Firebase project, so keeping them would let the copy send push
notifications to real residents), `user_sessions` and the one-time-code
tables. Residents simply log in again in the copied app.

---

## 4. Deploy the mobile API (`api`)

1. **Create** → **GitHub Repo** → `DruvisIII/citisense-frelean`.
2. Service **Settings**:
   * **Service name**: `api`
   * **Branch**: `claude/laughing-hopper-5w9btl`
   * **Root Directory**: `/citisense-mobile/api`
   * **Railway Config File**: `/citisense-mobile/api/railway.json`
   * **Networking → Generate Domain** (if it asks for a port: `8080`).
3. **Volume** (so photos survive redeploys): right-click the `api` service →
   **Attach volume** → **Mount path** `/app/uploads`.
4. **Variables** → **Raw Editor**, paste:

   ```
   DB_HOST=${{MySQL.MYSQLHOST}}
   DB_PORT=${{MySQL.MYSQLPORT}}
   DB_USER=${{MySQL.MYSQLUSER}}
   DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}
   DB_NAME=${{MySQL.MYSQLDATABASE}}
   ANNOUNCEMENT_MEDIA_BASE_URL=https://${{admin.RAILWAY_PUBLIC_DOMAIN}}/
   PUSH_DISPATCH_SECRET=<make up a new long random text>
   ```

   Then add the ones the app's features need (see the original API service's
   Variables tab for which ones it uses; copying a value changes nothing
   there):

   | Variable | What for |
   | --- | --- |
   | `ROBOFLOW_API_KEY` | photo classification when a report is submitted |
   | `BREVO_API_KEY` + `MAIL_FROM_EMAIL` (or `GMAIL_SCRIPT_URL` + `GMAIL_SCRIPT_SECRET`) | OTP and password-reset emails (`citisense-mobile/README.md`) |
   | `FEEDBACK_EMAIL` | where app feedback is emailed (default `citisensedevs@gmail.com`) |
   | `FIREBASE_SERVICE_ACCOUNT_JSON` | push notifications — the copy's own Firebase key, see step 7.3 |

   Reusing the same Roboflow / email keys does not change the original, but
   both copies then share those accounts' quotas.
5. Deploy. Check: open `https://<api>.up.railway.app/` — it must show
   `{"success":true,"message":"CitiSense API is running!","database":"Connected successfully"}`.

---

## 5. Deploy the admin website (`admin`)

1. **Create** → **GitHub Repo** → `DruvisIII/citisense-frelean`.
2. Service **Settings**:
   * **Service name**: `admin`
   * **Branch**: `claude/laughing-hopper-5w9btl`
   * **Root Directory**: `/CITISENSE`
   * **Railway Config File**: `/CITISENSE/railway.json`
   * **Networking → Generate Domain** (port `8080` if asked).
3. **Attach volume** → mount path `/app/uploads` (announcement pictures and
   admin profile pictures). Leave `CS_UPLOAD_ROOT` unset.
4. **Variables** → **Raw Editor**:

   ```
   DB_HOST=${{MySQL.MYSQLHOST}}
   DB_PORT=${{MySQL.MYSQLPORT}}
   DB_USER=${{MySQL.MYSQLUSER}}
   DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}
   DB_NAME=${{MySQL.MYSQLDATABASE}}
   CS_API_URL=https://${{api.RAILWAY_PUBLIC_DOMAIN}}/
   CS_MEDIA_FALLBACK_URL=https://${{api.RAILWAY_PUBLIC_DOMAIN}}/
   ```

   If the original admin service has `CS_DB_TIMEZONE` or
   `CS_DISPLAY_TIMEZONE`, add the same values here.
5. Deploy, then open `https://<admin>.up.railway.app/` → the admin login page.
   Log in with the same admin email and password as on the original site
   (the accounts were copied).
6. Redeploy `api` once, so `ANNOUNCEMENT_MEDIA_BASE_URL` picks up the admin
   address created in this step.

Every address above is a `${{…}}` reference to a service **in this
project**, so the copy cannot reach the original's database or services.

---

## 6. Copy the old pictures (one time)

Report photos, profile pictures and announcement pictures uploaded before
the copy are files on the original services' volumes, not in the database.
Each copied service has a switched-off importer that downloads the pictures
named in the copied database from the original's public addresses (only
plain GET requests, like opening the picture in a browser) into its own
volume.

1. On **both** `api` and `admin` (new project), add two variables:

   ```
   MEDIA_IMPORT_SOURCE_URL=https://<ORIGINAL api>.up.railway.app/ https://<ORIGINAL admin>.up.railway.app/
   MEDIA_IMPORT_KEY=<make up a long random text>
   ```

   (The original addresses are on the original services' Settings →
   Networking. You are only copying the address.)
2. After both redeploy, open in your browser:
   * `https://<NEW api>.up.railway.app/media_import.php?key=<MEDIA_IMPORT_KEY>`
   * `https://<NEW admin>.up.railway.app/admin/media_import.php?key=<MEDIA_IMPORT_KEY>`
3. Each shows a small report. If `"done": false`, open it again until it
   says `"done": true`. `failed_list` names pictures that no longer exist on
   the original (they are skipped).
4. **Delete both variables** from both services. The importer is then
   switched off again (the addresses answer "404").

---

## 7. The Flutter app

### 7.1 Point it at the new API

Either edit `citisense-mobile/lib/api_config.dart` and replace
`https://CHANGE-ME-frelean-api.up.railway.app` with your new API address
(no slash at the end), or keep the file and pass it when building:

```bash
flutter build apk --dart-define=API_URL=https://<NEW api>.up.railway.app
```

### 7.2 Its own app ID and Firebase project (done)

The copy is a separate app: Android app ID `com.citisense.frelean` and its
own Firebase project `citisense-frelean` (`lib/firebase_options.dart`,
`android/app/google-services.json`). It installs next to the original app
instead of replacing it, and its push notifications can never reach the
original app's phones. If an older build of the copy (`com.example.citisense`)
is on a phone, uninstall it; residents log in again in the new one.

### 7.3 Turn on push notifications

The admin website only saves report updates and announcements; the API's
`push_dispatch.php` sends the pushes for them. Two things are needed, in this
order (a dispatcher run without the key marks items as handled without
sending them):

1. **Firebase key on the API.** In the Firebase console, project
   `citisense-frelean` (not the original's `citisense-7d9f3`): Project
   settings → Service accounts → **Generate new private key**. In the new
   Railway project, `api` service → Variables, add
   `FIREBASE_SERVICE_ACCOUNT_JSON` and paste the whole file (or the file in
   base64). Redeploy `api`.
2. **Dispatcher worker.** In the new project: **+ Create** → **GitHub Repo**
   → `DruvisIII/citisense-frelean`, branch `claude/laughing-hopper-5w9btl`.
   Name the service `push-dispatcher`. Settings → **Root Directory**
   `/tools/push-dispatcher` (no public domain needed). Variables →
   Raw Editor:

   ```
   API_URL=https://${{api.RAILWAY_PUBLIC_DOMAIN}}
   PUSH_DISPATCH_SECRET=${{api.PUSH_DISPATCH_SECRET}}
   ```

   (Use your API service's name in place of `api` if it differs.) Deploy.
   It calls `push_dispatch.php` every 15 seconds
   (`DISPATCH_INTERVAL_SECONDS` to change that). Its log shows one line at
   start, then only runs that sent something, and any errors.

   The first call on a new database marks everything already there as
   sent, so old items are not pushed; pushes start from the next change.

Check: log in to the app on a phone (this saves the phone's push token),
allow notifications, then change one of that resident's reports in the
admin site. A "Report Update" push arrives within about 15 seconds, and the
worker's log shows `"pushesSent":1`. If it shows `"pushesSent":0`, look at
the `api` service's log for a line starting with `FCM:`.

---

## 8. Test the deployment

1. `https://<NEW api>/` → `"database":"Connected successfully"`.
2. Admin site: log in, open Dashboard, Reports, Users, Announcements,
   Messages, Analytics. All load and show the copied data.
3. Open a report that has a photo: the photo loads (from the new API).
4. App (built in step 7): log in as a resident → My Reports shows the copied
   reports with photos → submit a new report with a photo.
5. Admin site: the new report appears. Accept it.
6. App: the report shows **In Progress** and a notification appears.
7. Check the original is untouched: the new report and the status change are
   **not** in the original admin site.

---

## 9. Working on the copy from now on

* Push changes to `claude/laughing-hopper-5w9btl` of `citisense-frelean`.
  Only the services of the new project redeploy: each one watches its own
  folder (`railway.json`). The original services are deployed from the
  original repositories and never see these commits.
* Optional, as on the original: run the Overdue check every few minutes with
  a cron service (same repository, Root Directory `/CITISENSE`, same `DB_*`
  variables, Start Command `php cron/check_overdue.php`, Cron Schedule
  `*/5 * * * *`). Push notifications are sent by the `push-dispatcher`
  service (step 7.3).

## 10. New categories, points and leaderboards (copy only)

These features exist only in this copy. Nothing needs to be set up by hand:

* **Database.** The first time an administrator logs in to the new admin
  site (or the app loads categories), the copied database gets the missing
  categories (Blocked Drainage `CATE002`, Flooding `CATE005`, Blocked
  Pathways `CATE006`, Damaged Electrical Posts `CATE007`, Noise Disturbance
  `CATE008`) and two new tables, `report_points` and `points_log`. Nothing
  existing is changed. The same SQL is in
  `CITISENSE/database/citisense_update_2026_12_points.sql` if you prefer
  to run it yourself (on the NEW database only).
* **AI.** The photo AI still only recognises Waste Accumulation and
  Potholes (those are the only classes the Roboflow model was trained on).
  The five new categories are chosen by the resident.
* **Points.** Change the point values only in `csPointValues()` in
  `CITISENSE/admin/partial/rewards_core.php`, then copy that file over
  `citisense-mobile/api/rewards_core.php` (the two must stay identical;
  check with `bash tools/check_shared_files.sh`). Points are given when the
  barangay accepts a report: main report 10, duplicate 3, rejected or
  pending 0, and only once per resident per problem.
* **Where to see them.** Admin site: **Leaderboard** in the menu. App: the
  **Community leaderboard** card on Home, and "Points earned" in a
  report's details. Rebuild the app (step 7) to get the new screens.

## 11. Rewards (copy only)

The barangay adds rewards that residents redeem with their points.

* **Database.** Three new tables, `rewards`, `reward_redemptions` and
  `reward_eligibility`, are created automatically in the NEW database the
  first time the admin site or the app needs them. Nothing existing is
  changed.
* **Admin site.** **Rewards** in the menu (Community). Add or edit a
  reward (name, description, photo, points required, quantity, once per
  resident, active), deactivate it, and see every claim in **Claims
  History** (search, filter by reward, download as CSV). The stock goes
  down by itself with each claim and never below zero.
* **Points.** Earned points (the leaderboard ranking) never go down when a
  resident redeems. A redeemed reward is taken from the points the
  resident can still use: earned points minus points spent on rewards.
* **App.** Leaderboard, then the **Rewards** tab. The server checks the
  points, the stock and "once per resident" again for every claim, inside
  one database transaction, so two residents can never get the last item.
  When a resident reaches the points for a reward they get one
  notification (and a push, step 7.3); they are told again only after
  their points drop below it and rise again. Rebuild the app (step 7).
* **Photos.** Reward photos are saved on the `admin` volume
  (`/app/uploads/rewards/`). The app loads them through the API, so
  `ANNOUNCEMENT_MEDIA_BASE_URL` on `api` must be the new admin address
  (step 4), and the admin volume must be mounted (step 5).

## Troubleshooting

| Problem | Fix |
| --- | --- |
| `db-copy`: `Cannot connect to the ORIGINAL database` | The service must run in the ORIGINAL project, with `SOURCE_DATABASE_URL` = the original's `MYSQL_URL`. |
| `db-copy`: `Cannot connect to the NEW database` | `TARGET_DATABASE_URL` must be the new database's public address (step 3.1, host ends in `.proxy.rlwy.net`). |
| `db-copy`: `Both addresses are private` | It runs in the wrong project, or TARGET is not the public address. See step 3. |
| `db-copy`: `already has N tables` | The new database was already filled. Nothing to do; or, to start over, delete and re-add the new `MySQL` service (never the original's). |
| `Database connection failed.` on admin/api | Check the five `DB_*` variables and that the database service is named `MySQL`. |
| Report photos don't show in the admin | `CS_MEDIA_FALLBACK_URL` must be the new API address ending in `/`. |
| Announcement or reward pictures don't show in the app | `ANNOUNCEMENT_MEDIA_BASE_URL` on `api` must be the new admin address; redeploy `api`. |
| Photos disappear after a redeploy | The volume isn't mounted at exactly `/app/uploads`. |
