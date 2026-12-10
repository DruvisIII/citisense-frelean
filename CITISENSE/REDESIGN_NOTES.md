# CitiSense Admin — UI/UX Redesign Notes

The admin website now uses the same visual language as the CitiSense mobile app
(`UI_Mobile`): royal blue `#2563EB`, deep navy headings, slate body text, the
pale blue-grey page background `#F4F7FC`, white rounded cards, Roboto, pill
status badges and the new CitiSense mascot.

No database schema, authentication or dependency was changed. `api/`, `config/` and `vendor/` are untouched.

## Accept / Reject (Reports page)

- **Accept** moves a Pending report (and its repeat reports) to In Progress
  using the existing `update_report_status.php`. An optional completion date
  and message can be added in the same step.
- **Reject** uses the new `admin/reject_report.php`. Only Pending reports can
  be rejected, a reason is required, the reason is saved in `reporthistory`
  and sent to the resident as a notification.
- The "Rejected" status is found by name in the `stats` table. If it does not
  exist yet, the first rejection adds it as `STAT005` (one row of reference
  data; no table changes). To add it yourself instead:
  `INSERT INTO stats (statusID, statusName) VALUES ('STAT005', 'Rejected');`
- Rejected reports are left out of the Original/Duplicate grouping. This one
  line was added to the grouping query in `update_report_status.php`,
  `update_report_timeline.php`, `overdue_reports.php`, `reportView.php` and
  `partial/report_cycles.php`, so if the first report of a problem is
  rejected, the next report of that problem becomes the first one.

## How the front end is organised

| File                                      | Purpose                                                                                                                                                                                 |
| ----------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `css/citisense.css`                       | Shared design system: colour/size tokens, layout, sidebar, buttons, forms, cards, tables, badges, alerts, modals, drawer, toasts, empty states, responsive rules. Loaded on every page. |
| `css/<page>.css`                          | Only the rules unique to that page.                                                                                                                                                     |
| `js/citisense.js`                         | Shared behaviour: phone menu, modals, confirmation dialogs (`data-confirm`), toasts.                                                                                                    |
| `js/reports.js`                           | Reports page: details panel, Accept, Reject, Mark as Resolved, expected completion date.                                                                                                |
| `admin/partial/head.php`                  | Shared `<head>` (title, favicon, fonts, icons, stylesheets).                                                                                                                            |
| `admin/partial/sidebar.php`               | Navigation with active-page highlight and a "needs action" count.                                                                                                                       |
| `admin/partial/footer.php`, `scripts.php` | Footer; toast area, confirm dialog and shared JS.                                                                                                                                       |
| `admin/partial/helpers.php`               | `csEscape()`, `csStatusBadge()`, `csDate()` and other view helpers.                                                                                                                     |
| `admin/partial/report_cycles.php`         | Read-only Original/Duplicate classification that mirrors `update_report_status.php`, so the Reports page only offers actions the backend accepts.                                       |

Status colours are defined once (`--cs-pending`, `--cs-progress`,
`--cs-resolved`, `--cs-overdue`) and every badge shows an icon and the written
status, never colour alone.

## Entry points

- `index.php` (new): logged in → `admin/dashboard.php`, otherwise → `admin/login.php`.
- `admin/index.php` (new): the same for `/admin/`, instead of a directory listing.

## Internet-dependent pieces

Roboto (Google Fonts), Bootstrap Icons, Chart.js and Leaflet still load from
their CDNs, as before. If the connection fails, the map and chart areas show a
plain message, and the Issue Map and Analytics pages still show the same
information as text lists.

## Status IDs

The pages keep using the existing IDs: `STAT001` Pending, `STAT002` In Progress,
`STAT003` Resolved, `STAT004` Overdue.
`Rejected` uses the status row named "Rejected" (added as `STAT005` if it is missing).

---

# November 2026 update (admin website only)

Nothing in the mobile app was changed. All changes are in the admin website files.

## 1. Pictures on announcements

- **Create / Edit Announcement** now has an "Add pictures" area (click or drag and drop).
  You can add up to 6 JPG, PNG, WebP or GIF pictures, each up to 5 MB.
- While editing, you can remove existing pictures (and undo the removal before saving).
- Pictures show on each announcement card. Click a picture to open it full size,
  and use the arrows (or the arrow keys) to move between pictures.
- Each upload is checked to make sure it is a real picture, resized to at most
  1600 px, and saved under a random name in `CITISENSE/uploads/announcements/`.
  Saving it again this way also removes hidden photo data (EXIF), such as GPS location.
  **The web server must be able to write to this folder.** On XAMPP/Windows it already can.
- Deleting an announcement also deletes its pictures, comments and read records.

## 2. Sidebar scroll line removed

The sidebar no longer shows its vertical scrollbar. The menu fits on common laptop
screens (it becomes more compact on short screens). If a screen is very short, the
menu can still be scrolled with the mouse wheel, just without the visible bar.

## 3. Report status can be changed after acceptance

- Reports that are **In Progress** or **Overdue** have a **Change Status** button,
  in the list and in the report details panel. The options are Resolved,
  Rejected (a reason is required and is sent to the resident) and Back to Pending.
- **Rejected** reports have a **Restore** button that moves them back to Pending.
- **Resolved** reports stay closed, as before.
- The resident gets a notification each time the status changes.

## 4. Possible duplicate reports (new page: Reports > Possible Duplicates)

CitiSense compares open reports (Pending, In Progress and Overdue) in your barangay:

| Check                                          | Points       |
| ---------------------------------------------- | ------------ |
| Pinned within 15 m / 30 m / 60 m of each other | 45 / 35 / 20 |
| Same type of issue                             | 20           |
| Similar description words                      | 15 or 8      |
| Very similar photo / somewhat similar photo    | 30 / 15      |

Two reports are suggested when they score **55 or more**, and they must be close
together or have a very similar photo. Related suggestions are shown as one group,
with a suggested main report (the one already being worked on, otherwise the oldest).

**Nothing is rejected automatically.** For each report, the admin chooses:

- **Mark as Duplicate**: the report is set to Rejected, and the resident gets a message
  saying which report it duplicates.
- **Not a Duplicate**: the pair is remembered and not suggested again.

Reports that are possible duplicates also show a yellow "Possible duplicate of …"
tag on the Reports page. The original "same category + same location" grouping
is unchanged.

Photo comparison uses a small fingerprint of each report photo (GD is required,
and XAMPP includes it). The fingerprints are saved in `report_image_hashes`, so each photo
is only read once.

## 5. Messages (two-way communication, admin side)

New page: **Community > Messages**: **one conversation per resident** (changed 22 Nov 2026).

- The list shows one entry per resident (photo, name, last message, which report it
  was about, and a red count of new messages), newest first. Search finds residents by
  name, email or report ID; searching a name also lists residents you have not talked to
  yet ("Start a new conversation"). The **Residents** page has a **Message** button too.
- A conversation combines every message about all of that resident's reports, oldest
  first. Each message about a report shows a small tag (e.g. "Report REP002 ·
  Streetlight") that opens the report.
- **Profile** (button in the conversation header) slides in the resident's email,
  contact number, member-since date and all their reports with status.
- When writing, **About** chooses where the message goes:
  - a report: saved in `report_messages` (the chat under that report in the app),
    as before, and the resident gets a notification;
  - **General message**: saved in the new table `resident_messages` (`barangayID`,
    `userID`, `senderType`, `senderID`, `message`), with a notification
    (`reportID` empty). If your `notification` table requires a report, the
    message is still saved and only the notification is skipped.
- "Open Messages" on a report opens that resident's conversation with the report
  already chosen under **About**.
- **Reply to a specific message** (like Messenger): point at a message and click
  **Reply**. A "Replying to …" bar appears above the message box (✕ or Esc cancels),
  and **About** switches to the same report as the original. The sent message shows
  a quote of the original; clicking the quote jumps to it.
- **Delete a message**: point at it and click **Delete**. It is removed for everyone
  (also in the app). Replies that quoted it then say "Original message was deleted".
- Read state is kept per resident (`message_reads.threadType = 'resident'`,
  `threadID = userID`). The **Messages** menu badge counts residents with new messages.
- Code: `admin/partial/resident_messages.php`, `admin/messages.php`,
  `admin/messages_api.php`, `js/messages.js`.

**Replies** (Messages and comments) are stored in the new table `message_replies`
(`itemType`, `itemID` → `parentType`, `parentID`; types `report_message`,
`resident_message`, `announcement_comment`). Existing tables are not changed, so the
app keeps working; it shows replies as normal messages until it also reads this table.

**For the mobile app:** to show general messages in the resident's chat with the
barangay, the app should read (and may write) `resident_messages` rows for the
resident's `userID`, together with their `report_messages`.

**Announcement comments** (table `announcement_comments`) are shown directly under
each announcement on the **Announcements** page, not in Messages (changed 22 Nov 2026):

- Each card has a comments button ("3 comments · 2 from residents", plus a red
  "N new" badge). Clicking it opens the comments under the announcement.
- **Replies to a specific comment** (like Facebook): every comment has **Reply**.
  Replies are shown indented under the comment; a reply to a reply goes in the same
  place and names the person it answers. Deleting a barangay comment also deletes the
  replies below it (the confirmation says how many).
- The admin can **write a comment** right there (Ctrl + Enter posts), **hide / show**
  a resident's comment (hidden comments are kept, not deleted), and **delete** the
  barangay's own comments. Everything updates without reloading the page.
- New resident comments are marked "New". Opening the comments marks them as read.
  The **Announcements** menu item shows how many announcements have new comments.
- Old links such as `messages.php?type=announcement&id=34` now open
  `announcements.php#comments-34`.
- Code: `admin/partial/announcement_comments.php` (loading and drawing comments),
  `admin/announcement_comments_api.php` (post / hide / delete / mark as read),
  section 4 of `js/announcements.js`.

**For the mobile app (not changed here):** to let residents post on announcements
and see the new pictures, the app should:

- insert resident comments into `announcement_comments` with `senderType='resident'`
  and `senderID=<userID>`;
- show rows where `isHidden = 0`;
- show the pictures from `announcement_images.imagePath`, relative to the
  `CITISENSE/` folder, ordered by `sortOrder`.

Report messages already use `report_messages`, which the app may already read and write.

## 6. Mascot animation

- **Login page:** the mascot fades in, floats gently, and has a soft glow and sparkles.
  It tilts slightly toward the mouse, looks away while the password is typed,
  nods when the email looks complete, and hops when you log in. It gives a small
  shake if the login fails. The Log In button shows "Logging in…" to prevent
  double clicks.
- **Dashboard:** the mascot (`css/images/mascot-walk-camera.svg`) plays a 13-second loop in
  front of a soft scene (clouds, a tree, houses, bushes): it walks in with bouncy steps, lifts a
  phone and snaps a photo with a soft flash, shows happy eyes, a little hop and a green
  "captured" check, then walks back and rests. The animation lives inside the SVG, so it works
  in a plain `<img>` tag anywhere. The earlier waving version is kept as
  `css/images/mascot-wave-animated.svg` for use elsewhere.
- **Other pages:** the mascots on Announcements, Settings and Messages
  float slowly and wave when you point at them.
- All animation is turned off for users whose device is set to reduce motion.

## Database changes

All changes **only add new tables**. No existing table or column is changed or removed,
so the mobile app keeps working.

| New table               | Purpose                                                                                              |
| ----------------------- | ---------------------------------------------------------------------------------------------------- |
| `announcement_images`   | Pictures for each announcement (`announceID`, `imagePath`, `sortOrder`)                              |
| `announcement_comments` | Resident comments and barangay replies on announcements (`senderType` resident/barangay, `isHidden`) |
| `message_reads`         | Records, for each barangay, which conversations have been read (drives the unread counts)            |
| `duplicate_reviews`     | The admin's "duplicate / not a duplicate" decisions                                                  |
| `report_image_hashes`   | Cached photo fingerprints for duplicate detection                                                    |

It also adds one row to `status`: **`STAT005` – Rejected**, but only if no status named
"Rejected" exists yet.

You don't need to run anything: the admin site creates any missing tables the first time
an admin opens Reports, Announcements, Messages or Possible Duplicates. To set it up manually instead (for example, if the database user
can't create tables), import
`database/citisense_update_2026_11.sql` in phpMyAdmin. It is safe to run more than once.

## Troubleshooting: Database Check page

Log in, then open **`admin/db_check.php`**
(e.g. `http://localhost/CITISENSE/admin/db_check.php`). It runs every query used
by the new features against your database and shows the exact error message
for anything that fails, plus your MariaDB version, table collations, GD/fileinfo
status and whether the picture folder can be written. It changes no data.

### Fix (21 Nov 2026): "Illegal mix of collations"

In the `citisense` database, `reports`, `users` and `announcements` use
`utf8mb4_unicode_ci`, but `report_messages` (and the new tables) use
`utf8mb4_general_ci`. MariaDB refuses to join columns of different
collations, which broke the Messages page (and the comment counts on
Announcements). Every such join now names the collation explicitly
(`... COLLATE utf8mb4_unicode_ci`). No table had to be changed.

### Fix (21 Nov 2026): report photos not showing

The database stores paths like `uploads/reports/REP001.jpg`, but those files are
saved by the **mobile app's API**, which is usually a different folder in `htdocs`
than `CITISENSE`. The admin site was only looking in `CITISENSE/uploads/...`.

The admin site now searches for each photo in:

1. `CITISENSE/`
2. `CITISENSE/api/`
3. any folders listed in `CS_MEDIA_ROOTS` (`admin/partial/helpers.php`)
4. every other folder in `htdocs` that contains an `uploads` folder
   (e.g. `htdocs/citisense_api/uploads`, `htdocs/x/api/uploads`)
5. `CITISENSE/admin/` (admin profile pictures)

Photos found outside `CITISENSE` are sent by `admin/media.php`. It works only for
logged-in admins, only for picture files, and only inside those folders. Duplicate
photo comparison uses the same search.

If the photos are on another computer or a hosted server, set `CS_MEDIA_BASE_URL`
in `admin/partial/helpers.php` to that folder's web address instead.
**Database Check** (`admin/db_check.php`) shows which folder the photos were found
in, or which ones are missing and where it looked.

## Fixes (23 Nov 2026)

* **Change Status → Back to New** no longer asks for a message: the report simply returns to Pending (the server also ignores a message for this).
* **Report details (View)** now follow the report form of the CitiSense app: numbered sections **1 Photo · 2 Issue Category · 3 Location · 4 Description** ("What the resident said" is now "Description"). Location shows a small map with a pin (Leaflet + OpenStreetMap, like the app) and an "Open in Google Maps" link.
* **Download Summary (PDF / Word / CSV)**: `config/database.php` started with an empty line before `<?php`, which was sent before every file and broke the downloads. Removed; the export also clears any stray output before sending a file. PDF and Word need the Composer packages: the hosting must run `composer install` (the `vendor/` folder is not in Git).
* **Location** is no longer shown on the Reports and Possible Duplicates lists, only in View / View Report.
* **Report cards** (Reports, Possible Duplicates) list their details one per line with labels (Report ID, Type of issue, Submitted, Reported by).
* **Expected completion date** cannot be earlier than the day the report was accepted (the latest move to In Progress); the same day is allowed. Checked in the browser and on the server.
* **Uploads on hosting (Railway volume)**, admin service environment variables:
  * If the volume is mounted on the site's `uploads` folder (Railway: **`/app/uploads`**), nothing needs to be set: admin profile pictures (`uploads/profile_pictures/`) and announcement pictures (`uploads/announcements/`) are saved there. Leave `CS_UPLOAD_ROOT` empty in that case.
  * `CS_UPLOAD_ROOT` (only for a volume mounted elsewhere): the volume's mount path (e.g. `/data`). Admin profile pictures and announcement pictures are saved there and served through `admin/media.php`.
  * `CS_MEDIA_FALLBACK_URL`: the mobile API's address (e.g. `https://citisense-api-production.up.railway.app/`). Residents' report photos and profile pictures that are not on the admin server are loaded from there.

## Improvements (23 Nov 2026)

* **Summary report**: Blocked Drainage is left out of the downloaded summary (PDF / Word / CSV: totals, category and status breakdowns, report list) and of the older `generate_report.php`. The category itself is unchanged.
* **Issue Map**: hovering (or tapping) a hotspot shows its address, the total number of reports and the count per category.
* **Passwords** (`admin/partial/passwords.php`, `js/password-rules.js`): 10–64 characters, only letters, numbers and keyboard symbols (no spaces, emojis or other Unicode), with an uppercase and a lowercase letter, a number and a symbol, and not containing the email name. Checked in the browser (live checklist) and always again on the server. Used by Settings › Change password and by Forgot password. Passwords are stored with `password_hash()`.
* **Login**: "Welcome back to CitiSense, Admin!", a link to Forgot password, and a faint barangay skyline (houses, buildings, trees, clouds) on the blue panel. The password is now checked before the account type is revealed, and the session ID is renewed after login.
* **Forgot password for administrators** (`admin/forgot_password.php`): email → 6-digit code → new password. It reuses the residents' recovery of the mobile API (`forgot_password.php` sends the code, `verify_otp.php` checks it; codes expire after 5 minutes, 5 tries, 1 per minute) and saves the new password on the admin site with the admin password rules; all reset records are then deleted, so a code cannot be used twice. Only admin accounts get an email; the page shows the same message for every email address.
  * Admin service variable: `CS_API_URL` = the mobile API address (if not set, `CS_MEDIA_FALLBACK_URL` is used). The email account is configured on the API service.
* **Possible Duplicates**: the suggested main report has no "Mark as Duplicate" button, and the server refuses to mark it (`duplicate_review.php`, action `check_duplicate`, asked before anything is closed).
* **Messages**: report replies use the same notification text as the mobile API, so the app does not show them twice; "About" defaults to the resident's latest report (general messages are only delivered as a notification because the app has no chat for them yet); an open conversation updates itself every 15 seconds.
* **Layout**: dropdowns and date pickers look the same on all phones; the report details buttons wrap on small phones; the Dashboard map loads from the same CDN as the other maps.

## Duplicate reports follow their main report; Issue Map groups within 60 m (24 Nov 2026)

* **Mark as Duplicate no longer rejects the report.** It links the report to the main report
  (`duplicate_reviews`, `decision = 'linked'`, `reportA` = duplicate, `reportB` = main; no new table) and
  gives it the main report's current status. Its resident is notified that the report follows the main report.
* **Status sync** (`admin/partial/duplicate_links.php`, `csSyncLinkedDuplicates()`): every status change of a
  main report is copied to its linked duplicates in the same database transaction, with a history entry and a
  notification for each resident (shown in the mobile app). Used by: Accept / Resolve / Back to New / Reject
  (`update_report_status.php`), Reject of a Pending report (`reject_report.php`), new completion date and
  Overdue → In Progress (`update_report_timeline.php`), and the automatic Overdue check (`overdue_reports.php`).
  The expected completion date is copied too.
* A linked duplicate cannot be changed on its own (the endpoints answer with which report to change instead).
  On the Reports page it shows "Duplicate of report … · follows its status" and only **View**; the main report
  shows how many duplicates follow it. Linked reports are no longer suggested on Possible Duplicates.
* Linking never forms chains or circles: linking to a report that is itself a duplicate uses its main report,
  and a main report cannot become the duplicate of its own duplicate.
* Reports marked as duplicates **before** this change were rejected; they stay Rejected (use Restore to New and
  mark them again if needed).
* **Issue Map**: report locations within 60 m of each other (directly or through a chain of nearby places) are
  shown as one pin with the total number of reports; hovering or tapping it shows the count per category.
  The "Places with the most reports" list uses the same groups. Grouping is calculated on every page load and
  only affects the display; reports keep their own locations in the database.

### Update (24 Nov 2026): marked duplicates stay visible until the main report is settled
* **Expected completion date**: a duplicate gets the main report's date when it is marked (if the main report
  already has one) and every time the date changes.
* **View on the main report** lists its "Duplicate reports (N)": photo, ID, type, date, resident, place,
  status and a View button for each.
* **Possible Duplicates**: after Mark as Duplicate the report stays in its group, marked "Marked as duplicate of
  report …", with a "Next:" note and an "Open report" button. The group leaves the page only when the main
  report is **accepted and has an expected completion date**. Reports marked after that leave at once.

## Resident feedback on resolved reports (24 Nov 2026)

The CitiSense app lets a resident answer, once a report is Resolved: is it fixed (yes/no), a 1–5 rating and an
optional comment (table `report_feedback`, written by the mobile API). The admin site now shows it:
* **Reports › Resident Feedback** (`admin/feedback.php`): every feedback, newest first, with filters All /
  Not fixed / Fixed, a summary (count, average rating, "not fixed" count), and buttons to open the report or
  message the resident. Feedback that is "not fixed" has a red edge.
* **Menu badge**: number of feedback that is new or was changed since the page was last opened (remembered in
  `message_reads`, threadType 'feedback'). Opening the page clears it.
* **Reports page**: resolved reports show "Resident feedback: fixed / not fixed · N/5"; their View has a
  "Resident feedback" section with the answer, stars and comment.
* "Not fixed" answers also appear in Messages, as before (the app adds them to the report's conversation).
* No database change; works (shows "No feedback yet") before the table exists.

## Fixes and improvements (25 Nov 2026)

### View Report opens the report where you are
* **View / View Report** on Possible Duplicates, Resident Feedback, Issue Map, Dashboard and Messages now
  opens the report's details panel **on that page**. It no longer jumps to the Reports page or to its
  **All** tab. On the Reports page, opening a report never changes the tab, filters or page number.
* Reports that are not on the current page are loaded from the new **`admin/report_details.php`**
  (JSON, only the admin's own barangay). The panel and its dialogs (Accept, Reject, Resolve, Change
  Status) are shared: `admin/partial/report_drawer.php`, data from `admin/partial/report_details.php`,
  behaviour in `js/reports.js` (any element with `data-view="REPORTID"`).
* The open report is kept in the address (`?open=REP001`): a refresh, or the reload after an action,
  shows the same report on the same page. Old links such as `reports.php?open=REP001` still work.

### Duplicates: only confirmed ones are "Duplicate of …"
* **Possible Duplicates**: after **Mark as Duplicate** the report leaves the page at once (no more
  "Marked as duplicate of …" line or "Open report" note). The link to its main report stays in
  `duplicate_reviews` (`decision = 'linked'`).
* **Reports page**: confirmed duplicates are no longer separate entries (in any tab, and not counted
  in the tab numbers). They are listed in **View** of their main report under "Confirmed duplicate
  reports". Searching for a duplicate's ID shows its main report.
* Labels: **Suggested main report** (has confirmed duplicates but is not accepted yet, or is the
  suggested main report of a possible-duplicate group) and **Main report** (accepted). The suggestion
  check says "Possible duplicate of … · not confirmed" with a Review link.
* "Duplicate of report …" appears **only** for reports an administrator marked. The older automatic
  grouping (same issue type at the same saved location) now says "Same place and type of issue as
  report …" instead of "Same problem as …".

### Dates and times
* One rule for the whole admin site (`config/timezone.php`, loaded by `config/database.php`):
  dates are **stored in UTC** and **shown in Philippine time (Asia/Manila)**.
  * The MySQL connection uses the storage timezone (`SET time_zone`), so `NOW()` and `TIMESTAMP`
    columns agree with PHP.
  * Everything the admin site saves uses `csDbNow()` / `csToDb()`; everything it shows goes through
    `csDate()` / `csTimeAgo()`, which convert to Philippine time. "4 hours ago" and the clock time now
    match, and refreshing never changes them.
  * The expected completion date the admin picks (Philippine time) is saved in UTC; the Reports date
    filters, Analytics (grouping by day) and the downloaded summary use Philippine calendar days.
* Optional environment variables: `CS_DB_TIMEZONE` (default `UTC`) and `CS_DISPLAY_TIMEZONE`
  (default `Asia/Manila`). **The mobile API must save dates in the same timezone.** If it saves
  Philippine time instead, set `CS_DB_TIMEZONE=Asia/Manila`. **Database Check** (`admin/db_check.php`)
  now shows both clocks and the newest report's stored/shown time, and warns when reports appear to be
  in the future.
* Expected completion dates saved **before** this change were stored as Philippine time; open
  reports may show them 8 hours later until the date is saved again.

### Issue Map
* A place's **View** now opens a list of **every** report counted in its pin (all places within 60 m),
  with All / Open only, and each report opens in place. Clicking a hotspot on the map opens the same
  list. Before, View searched the Reports page for one address only, so most reports were missing.
* "Open" means Pending, In Progress or Overdue (Rejected reports are no longer counted as open). The
  pin, the list and the View panel use the same report IDs, so the numbers always match.
* The sidebar menu is no longer covered by the map: every map gets its own stacking context
  (`isolation: isolate`), so Leaflet's layers (z-index 400–1000) stay inside the map.

### Administrator email
* No admin email is hard-coded in this website: it is the login email stored in `users`. Run
  `database/update_admin_email_2026_11.sql` once to change `07dablo.christille@gmail.com` to
  `brgyduljo.fatima@gmail.com` (only that admin account). If the **mobile API's** mail settings
  (sender / SMTP user on Railway) use the old address, change them there too.
* The admin's **name** is also only in `users`: run `database/update_admin_name_2026_11.sql` once to
  change "Christille Dablo" to **Duljo-Fatima Admin** (first name `Duljo-Fatima`, last name `Admin`;
  only the admin account with that name). Log out and in again to see the new name in the sidebar
  and the Dashboard greeting.

### Layout
* **Dropdowns**: every `select.cs-select` becomes the same custom dropdown on every device (iPhone
  included): `CitiSense.enhanceSelect()` in `js/citisense.js`. The real `<select>` stays underneath,
  so forms, `required`, `select.value` and `change` events keep working. Keyboard: arrows, Home/End,
  Enter, Esc, type to jump. The list opens upward when there is no room below and is never cut off
  by a dialog. Add `data-native` to a select to keep the browser's own picker.
* **No overflow**: long words (emails, addresses, IDs) wrap inside cards, dialogs and the details
  panel; wide tables scroll inside their card; buttons wrap on phones. The Reports tabs show as a
  3 × 2 grid on phones, and on tablets the chosen tab is scrolled into view.
* **Login on phones and tablets** keeps the desktop design: the blue brand panel (clouds, skyline,
  badge, tagline) becomes a header and the form sits in a white card over it. It fits a 390 × 844
  phone without scrolling. The forgot-password page uses the same layout.
* **Dashboard › Report summary**: each card lays out by its own width (CSS container query). Narrow
  cards: icon, number and label stacked and centred. Wide cards: one centred row. Phones: Total
  Reports across the top, then two by two. Tablets: two wide cards, then three.

No database table or column was changed.

### Issue Map hotspots: numbers on every spot (25 Nov 2026)
* Every spot drawn on the heatmap now shows its total and the count per category: hover with a mouse,
  or tap on a phone/tablet. Before, there was one hover area per group, at the group's centre, so
  spots of a group that covers several places within 60 m showed nothing.
* Each saved location with reports has its own hover/tap area (about the size of the drawn spot),
  showing its group's numbers (places within 60 m are counted together, as in the list).
* Mouse: hover shows the numbers, click opens the list of reports. Touch: the first tap shows the
  numbers, a second tap on the same spot opens the list, tapping empty map closes the numbers.
* The tooltip always stays inside the map: below the spot when there is no room above, moved sideways
  near the left/right edges, and moved over the spot on very small maps.

## Duplicates' dates, automatic Overdue, accurate counts, banning residents (29 Nov 2026)

### Confirmed duplicates use their main report's date
* A confirmed duplicate (marked on Possible Duplicates) has **no date of its own**. Its details panel shows
  "Expected completion date … Inherited from main report …" with a link to the main report, and no date form.
  The server refuses a separate date (`update_report_timeline.php`, 409).
* Saving the main report's date copies it to all its confirmed duplicates in the same transaction, also for
  the duplicates of the repeat reports at the same place. Its status (including Overdue) follows the main
  report too. Reports that are only *possible* duplicates keep their own date until they are confirmed.

### Automatic Overdue (`admin/partial/overdue.php`)
* A report becomes **Overdue** when it is In Progress, has a real expected completion date (not the
  placeholder the app fills in at submission), and that date and time has passed. Repeat reports at the same
  place and confirmed duplicates change with it. Each change gets a history entry and a notification.
  Resolved and Rejected reports are never touched. A new date before the deadline simply moves the deadline;
  a new date on an Overdue report moves it back to In Progress (as before).
* Fixed: a report accepted **without** a date was treated as already overdue by the old check
  (`overdue_reports.php`), which was never called. The old endpoint now uses the shared check.
* When it runs:
  1. on every admin page (one quick query when nothing is due);
  2. **every minute while an admin page is open**: `js/report-live.js` calls `admin/report_counts.php`, which
     runs the check and returns fresh counts. Numbers update without reloading; the Reports page refreshes its
     list by itself (or shows a "Refresh the list" notice if the admin is busy in a dialog);
  3. **from the scheduled job `cron/check_overdue.php`**, so statuses are right in the mobile app even when no
     administrator is logged in. Set up ONE of:
     * a cron command every 5 minutes: `php cron/check_overdue.php` (Railway: a service with a Cron Schedule
       `*/5 * * * *` and this start command, same environment variables as the admin site);
     * an always-running worker: `php cron/check_overdue.php --loop=60`;
     * a web scheduler (e.g. cron-job.org): set `CS_CRON_TOKEN` on the admin site and call
       `https://<admin-site>/cron/check_overdue.php?token=<CS_CRON_TOKEN>`. Without `CS_CRON_TOKEN` the web
       route answers 404.
  * **Database Check** shows how many reports are due right now.

### One set of counts (`admin/partial/report_counts.php`)
* Dashboard summary cards, "Reports need your attention", the **Reports** menu badge, the Reports page tabs,
  the Issue Map and Analytics now count reports the same way: every problem once, under its current status.
  **Confirmed duplicates are not counted separately** (they are inside their main report).
  Total = the Reports page's All tab (it includes Rejected; the Total card says "incl. N rejected").
* **New reports** = Pending reports (submitted, not yet accepted, rejected or marked as duplicate). The
  attention box and the menu badge show this same number and link to the New tab; Overdue reports are
  mentioned separately in the box. Both update every minute without reloading.

### Banning residents (Residents page)
* **Ban User** / **Unban User** with a confirmation dialog (optional reason for the barangay's records).
  Residents page has two lists: **Residents** (not banned) and **Banned Users** (date, by whom, reason).
  Endpoint: `admin/user_ban.php` (admin of the same barangay, residents only, JSON only).
* Stored in the new table **`user_bans`** (one row per ban, active while `liftedAt IS NULL`; lifted bans
  are kept). No column of `users` is changed and nothing is deleted.
* **Database enforcement:** triggers (`cs_ban_guard_*`) refuse new reports, report messages, general messages,
  announcement comments and report feedback from a banned resident with
  "Your CitiSense account has been banned by the barangay. Please contact your barangay office."
  (MySQL error 1644, SQLSTATE 45000). The admin site creates them automatically; Database Check shows their
  status; `database/user_bans_2026_11.sql` creates them by hand if the site's database user lacks the
  TRIGGER permission.
* **Mobile API (separate project, not in this repository) — still to do:** refuse the **login** and every
  **authenticated request** of a banned resident, with the message above. Add after the password check in
  the login, and in the shared check used by authenticated endpoints:

  ```php
  $stmt = $conn->prepare("SELECT 1 FROM user_bans WHERE userID = ? AND liftedAt IS NULL LIMIT 1");
  $stmt->bind_param("s", $userID);
  $stmt->execute();
  if ($stmt->get_result()->fetch_assoc()) {
      http_response_code(403);
      echo json_encode(["success" => false, "banned" => true,
          "message" => "Your CitiSense account has been banned by the barangay. Please contact your barangay office."]);
      exit;
  }
  ```
  Until then, a banned resident can still log in and read in the app, but cannot send anything (triggers).
* **Links to a resident's record:** on Announcements (comments and replies) and Messages (conversation header,
  messages, Profile panel), a resident's name or picture opens `users.php?user=<userID>`: the right list
  (Residents or Banned Users), the right page, with the row highlighted. Found by user ID, never by name. The
  conversation list on Messages still opens the conversation.

## Announcement comment counter (2 Dec 2026)

* The badge beside **Announcements** in the menu now counts **new resident comments** (before: the number of
  announcements with new comments). It is the sum of the "N new" badges on the Announcements page; both come
  from `annUnreadCommentCounts()` (`admin/partial/announcement_comments.php`), calculated from the database.
  "New" is unchanged: a visible resident comment posted after the barangay last viewed that announcement's
  comments (`message_reads`, threadType 'announcement') and after the barangay's own latest comment there.
  Hidden comments are not counted.
* **Viewed = really shown.** Comments count as viewed only when the comment list is open, the browser tab is
  visible and the list is on screen. The page then sends the newest comment it displayed (`read` with
  `upTo`), and only comments up to that one are marked; a comment that arrived a moment later stays new.
  The mark only moves forward, so viewed comments are never counted again. Opening the Announcements page
  without opening the comments marks nothing. Posting a comment or reply marks only what was on the page
  (`seenUpTo`).
* **Live, without reloading:** `js/report-live.js` (already used for the report counts) asks
  `admin/report_counts.php` every 20 seconds on the Announcements page and every minute on other pages; the
  answer now also has the new-comment numbers. The menu badge updates on every page; on the Announcements
  page each "N new" badge updates, and an open comment list adds comments posted meanwhile (`since` action,
  no duplicates) and marks them viewed when they are on screen. Opening a list loads anything that arrived
  after the page was opened, at once. No new table, endpoint or polling loop was added.

## Downloads, pop-ups and photos (2 Dec 2026)

### Downloaded summary uses the same numbers as the pages
* **Download Summary** stays on the Reports page only, with the same dialog and periods as before.
* `admin/export_reports.php` now counts like the Dashboard and Analytics (`partial/report_counts.php`):
  confirmed duplicates are counted with their main report, and statuses are current (the automatic Overdue
  check runs first). The report list in the file has exactly the reports in the total.
* Blocked Drainage stays left out of the whole downloaded summary (totals, statuses, types and the report
  list), as decided on 23 Nov.
* The PDF / Word / CSV layouts are unchanged.

### Pop-up windows
* Every dialog is a centred box sized to its content (520 px wide, small ones 420 px, Issue Map list 640 px),
  16 px from the screen edges on phones (no more full-width bottom sheet). The header and buttons stay
  visible; long content scrolls inside the dialog. This also fixes dialogs that had stretched to the full
  window width (an overflow rule from 25 Nov overrode their size).
* Escape now closes only the top window (before, it also closed the report details behind a dialog).

### Report photos open in an overlay
* Report photos (details panel: main photo and "Photo 2, 3…"; Possible Duplicates) open in an overlay on the
  same page (`CitiSense.viewPhoto`, links with `data-photo-view`): proportions kept, always inside the screen,
  Close button / click outside / Escape to close, arrows for several photos. Same image address as before;
  Ctrl/Cmd-click still opens a new tab. The Announcements picture viewer is unchanged.

## Counters, full map and announcement comments (3 Dec 2026)

### Menu badges update by themselves
* `admin/report_counts.php` (already asked by `js/report-live.js`) now also returns the Messages,
  Resident Feedback and Possible Duplicates numbers, with the same functions the menu uses, so every menu
  badge updates without reloading. Messages: opening a conversation (and the page's 15-second refresh)
  updates the badge. Feedback: viewing the page clears it. Reports and Possible Duplicates change only when
  the administrator acts on a report, not by viewing the page. Announcements: unchanged (2 Dec).

### Dashboard "Open Full Map"
* Opens the same dashboard map full screen over the page (no new page or tab), with a Close button and
  Escape. Zoom and the heat layer keep working; the map is resized on open and close.

### Announcement comments
* Times ("Just now", "5 minutes ago", …) update every 30 seconds while the page is open, from the comment's
  real posting time and the server clock.
* Replies are shown under the exact comment they answer, any number of levels (indentation stops growing
  after the third level), each with "Replying to <name>".
* Deleting a comment deletes only that comment. Its replies stay, move up to the nearest comment that still
  exists (or become top-level), and show "Replying to a comment that was removed". The same happens when a
  resident deletes a comment in the app. The deleted comment's row in `message_replies` is kept for this.
  No database changes.
* The administrator's own profile picture is shown beside their comments (megaphone icon only when there
  is no picture).
* Comments deleted while the Announcements page is open (by a resident in the app, or in another tab) leave
  the list at the next live check (every 20 seconds), without reloading; their replies stay and move as
  above. The "N comments" text updates too. (`report_counts.php` now also sends the number of comments per
  announcement; the `since` action sends the IDs that still exist.)

### Resident Feedback list updates by itself
* When new or updated feedback arrives while the Feedback page is open (and in front of the administrator),
  the list and the summary numbers are loaded again without reloading. This counts as seeing it, like
  opening the page, so the menu badge goes back to 0. Items already tagged New / Updated keep their tag.

## Custom date range for Download Summary (3 Dec 2026)
* The Download Summary dialog (Reports page) has a new "Custom date range" choice in the Time period list.
  Choosing it shows a Start date and an End date; the other periods work exactly as before (no dates sent).
* The summary uses only reports from the start of the start date to the end of the end date (Philippine
  time), through the same filter, counting rules and PDF / Word / CSV layouts as the other periods
  (`admin/export_reports.php`). The file shows "Custom Date Range" with the chosen dates.
* Missing dates or an end date before the start date: a message in the dialog and no download. The server
  checks the same and answers with a clear message.

## Compare side by side, Analytics status chart (3 Dec 2026)
* **Compare them side by side** (details panel of a possible duplicate, on every page with the panel) now
  opens a window over the page instead of going to another page: one column per chosen report (photo,
  status, type, title, description, location, date reported, resident, target date). All reports of the
  group are chosen at first; on Possible Duplicates the reports of other groups can be added. Many columns
  scroll sideways. Close / Back to the report / Escape return to the details; "Open this report" shows
  another report's details. The data comes from report_details.php (as the panel); no new endpoint.
* **Analytics › Reports over time**: with a status chosen in the filters, only that status's line is drawn
  (no "All reports" line), with its legend and subtitle. The status colours now come from the site's colour
  tokens (--cs-pending, --cs-progress, --cs-resolved, --cs-overdue); Pending was a slightly lighter orange
  in this chart only.
* `$csAssetVersion` 2.6 so browsers load the new scripts and styles.

## Top bar on smaller screens (3 Dec 2026)
* Tablets and phones (1024 px and narrower): the Menu button is on the left and CitiSense on the right
  (one CSS `order` rule on `.cs-topbar .cs-brand`). The menu itself is unchanged. `$csAssetVersion` 2.7.

## Live counters every 20 seconds; Reports and Possible Duplicates only go up (3 Dec 2026)
* `js/report-live.js` checks the counts every 20 seconds on every page (was 1 minute outside Announcements).
* The Reports "new" number (menu badge, Dashboard box) and the Possible Duplicates badge only go UP
  automatically. They go down only when the administrator acts on a report (the page reloads with the new
  numbers), never by themselves, e.g. not when the automatic Overdue check changes a Pending report.
  `$csAssetVersion` 2.8.

## Settings cards, password fields, login link, Residents counters (Dec 2026)

- **Settings:** the Profile picture and Account information cards are the same height when they sit side by side (wider than 1100 px). In the profile card the picture, name, email and role are centred, and the picture buttons sit at the bottom. Narrower screens keep the earlier stacked layout. Only `css/settings.css` changed.
- **Show / hide password:** one script, `js/password-toggle.js` (`[data-toggle-password="inputId"]`), is used by Log in, Forgot password (New password + Type it again) and Settings (all three fields). It replaces the two copies that were inline in `login.php` and `settings.php`. Every password field now looks like the login one: a lock icon on the left, and "Show"/"Hide" with an eye icon on the right. Validation and the password rules are unchanged.
- **Log in:** "Forgot your password?" is right-aligned with the fields (`.login-help.login-forgot`). The "Back to log in" link on the Forgot password page is unchanged.
- **Residents counters:** "N active residents" and the Residents / Banned Users tab counts refresh every 20 seconds through the existing live check (`admin/report_counts.php` → `counts.residents`, `counts.banned`; `data-live-count` in `users.php`). No extra request or timer. The count query is now a single function, `csResidentCounts()` (partial/bans.php), used by both. The list itself still updates on reload.
- Announcements, Resident Feedback, Reports and Possible Duplicates already check every 20 seconds (earlier change). The Reports and Possible Duplicates badges only go up automatically, and go down after an admin action.
