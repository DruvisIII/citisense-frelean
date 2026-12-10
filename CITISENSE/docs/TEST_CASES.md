# CitiSense Admin Test Cases

Dec 3, 2026 · Admin website

## How to use this document

There are 122 manual test cases covering every feature added to the CitiSense admin website in November and December 2026. Run each one, write what happened in **Actual result**, and set **Status** to Pass, Fail or Blocked.

**Before testing, prepare:**

- **Devices:** a computer with Chrome or Edge, an iPhone (Safari), an Android phone and a tablet. On the computer, the browser's developer tools (F12 › device toolbar) give the widths 1440, 1024, 768, 390 and 320 px.
- **Database:** a test copy of the citisense database, not the live one (phpMyAdmin: Export, then Import as citisense_test, and set DB_NAME=citisense_test on the admin site). Some cases ban residents and change report statuses.
- **Accounts:** the barangay admin account, two residents with the same first and last name (Resident A and Resident A2), Resident B, and at least 10 more residents so the Residents list has a second page.
- **Data:** reports in every status (Pending, In Progress, Overdue, Resolved, Rejected); 2–3 Pending reports of the same type within about 60 m of each other (so they appear on Possible Duplicates); a Resolved report with resident feedback; an announcement with a resident's comment and a reply; a Messages conversation with Resident A; a Blocked Drainage report; reports on at least 3 different days in one month (for Download Summary); a second browser or phone with the CitiSense app to post comments, messages and feedback while the admin site is open.
- **Backend:** the latest admin website deployed, and the scheduled Overdue check set up (php cron/check_overdue.php every 5 minutes, see REDESIGN_NOTES.md).

**Columns:** ID, Scenario, Steps, Expected result, Actual result, Status. IDs are grouped by feature (VW = View, DP = duplicates, TZ = time zone, MP = Issue Map, AD = admin account, UI = layout, DT = duplicate dates, OD = Overdue, CT = counts, NW = new reports, BN = bans, RR = resident records, OT = other features, LC = live counters, FM = full map, AC = announcement comments, FB = feedback list, DS = Download Summary, PU = pop-ups and photos, CP = compare side by side, AN = Analytics chart), so a failed case can be referenced in a bug report.

**Useful SQL** (run on the test database in phpMyAdmin or MySQL Workbench; dates in the database are UTC):

```sql
-- Statuses: STAT001 Pending, STAT002 In Progress, STAT003 Resolved, STAT004 Overdue, STAT005 Rejected.

-- Make an In Progress report's expected completion date pass (as if time went by):
UPDATE reports SET timeline = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE reportID = 'REP___';

-- Count reports the way the admin site does (confirmed duplicates left out):
SELECT s.statusName, COUNT(*) AS total
FROM reports r JOIN stats s ON s.statusID = r.statusID
WHERE r.barangayID = 'BRG___'
  AND r.reportID NOT IN (SELECT reportA COLLATE utf8mb4_unicode_ci FROM duplicate_reviews WHERE decision = 'linked')
GROUP BY s.statusName;

-- Confirmed duplicates (reportA = duplicate, reportB = its main report):
SELECT reportA, reportB, decidedAt FROM duplicate_reviews WHERE decision = 'linked';

-- Bans:
SELECT userID, reason, bannedAt, liftedAt FROM user_bans ORDER BY banID DESC;

-- Reports in a custom date range (Philippine dates, here Nov 1–30), counted like Download Summary
-- (confirmed duplicates and Blocked Drainage left out):
SELECT COUNT(*) AS total FROM reports r
WHERE r.barangayID = 'BRG___'
  AND r.dateReported >= CONVERT_TZ('2026-11-01 00:00:00', '+08:00', '+00:00')
  AND r.dateReported <  CONVERT_TZ('2026-12-01 00:00:00', '+08:00', '+00:00')
  AND r.reportID NOT IN (SELECT reportA COLLATE utf8mb4_unicode_ci FROM duplicate_reviews WHERE decision = 'linked')
  AND r.categoryID NOT IN (SELECT categoryID FROM categories WHERE LOWER(TRIM(categoryName)) = 'blocked drainage');

-- Announcement comments and which comment each one replies to:
SELECT c.commentID, c.senderType, c.message, c.created_at, m.parentID AS replyTo
FROM announcement_comments c
LEFT JOIN message_replies m ON m.itemType = 'announcement_comment' AND m.itemID = c.commentID
WHERE c.announceID = ___ ORDER BY c.commentID;

```

## 1. Opening a report in place (View)

View and View Report open the report's details panel on the page you are on. The page, tab, filters and page number stay the same.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| VW-01 | View on the Reports page | Reports › In Progress tab, page 2 (if any), with a search or type filter. Click View on a report, then Close. | The details panel opens on the right. The address gains &open=REP…, but the tab, filters and page stay. After closing, the list is as before (no jump to All). | | |
| VW-02 | View from Possible Duplicates | Possible Duplicates › View Report on any report. | The report's details open on the Possible Duplicates page. You are not sent to Reports. | | |
| VW-03 | View from Resident Feedback | Reports › Resident Feedback › View Report. | The details of that feedback's report open on the Feedback page. | | |
| VW-04 | View from the Issue Map | Issue Map › View beside a place › View on one report in the list › Close. | The place's report list opens, then the report's details open on the map page. Closing the details brings the list back. | | |
| VW-05 | View from Dashboard and Messages | Dashboard › click a report under Latest reports. Messages › open a conversation › click a report tag ("Report REP… · Pothole"). | The details open on the same page each time. | | |
| VW-06 | Refresh keeps the report open | Open a report's details on any page. Press F5. | The page reloads with the same report's details open. | | |
| VW-07 | Action from another page | Possible Duplicates › View Report on a Pending report › Accept › confirm. | Success message. You stay on Possible Duplicates and the report shows In Progress. | | |
| VW-08 | Old links | Open reports.php?open=REP___ for a report that is not on the first page of the New tab. | The New tab shows and that report's details open on top. | | |

## 2. Possible Duplicates and confirmed duplicates

A report becomes a confirmed duplicate only when an administrator marks it on Possible Duplicates. Confirmed duplicates are listed inside their main report, not as separate reports.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| DP-01 | Mark as Duplicate | Possible Duplicates › Mark as Duplicate on a report that is not the main report › keep "Same problem as" = the main report › confirm. | Success message naming the main report. The marked report disappears from the page (no "Marked as duplicate of…" line, no Open report button). SQL: the pair is in duplicate_reviews with decision = 'linked'. | | |
| DP-02 | Main report cannot be marked | Look at the report tagged Suggested main report in a group. | It has no Mark as Duplicate button. | | |
| DP-03 | Not a Duplicate | Not a Duplicate on a report › confirm. | It is no longer suggested in that group and stays an ordinary report on Reports. | | |
| DP-04 | Duplicates not listed separately | After DP-01: Reports › All, then the tab of the duplicate's status. | The duplicate is not in any tab or tab number. Its main report says "N confirmed duplicate report(s) follow this report · see them in View". | | |
| DP-05 | Duplicates inside the main report | View the main report. Click View on a duplicate in its list. | A section Confirmed duplicate reports (N) lists each duplicate with photo, ID, type, date, resident and status. The duplicate shows "Confirmed duplicate of report …" and Open main report. | | |
| DP-06 | Search a duplicate's ID | Reports › search for the duplicate's report ID. | The main report is listed. | | |
| DP-07 | Main report labels | Reports › All: look at the main report while it is Pending. Accept it and look again. | Pending: Suggested main report (outlined tag). Accepted: Main report (solid blue tag), in the list and in View. | | |
| DP-08 | No "Duplicate of" before confirming | Reports: look at a report that is only suggested on Possible Duplicates, and at two reports with the same saved location. | Suggested: "Possible duplicate of … · not confirmed" with Review. Same location: "Same place and type of issue as report …". Never "Duplicate of report …". | | |
| DP-09 | Duplicates follow the main status | Mark the main report as Resolved. | Its confirmed duplicates become Resolved too, and each duplicate's resident gets a notification. | | |

## 3. Dates and times

Dates are stored in UTC and shown in Philippine time (UTC+8) everywhere.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| TZ-01 | Submission time | Submit a report from the mobile app and note the phone's clock. Open it on Reports, then refresh. | Submitted shows today and the time it was sent. The Dashboard says "Just now" or "N minutes ago". Refreshing does not change it. | | |
| TZ-02 | Relative time | Look at a report sent about 4 hours ago. | Dashboard: "4 hours ago". Reports: a time 4 hours before now. | | |
| TZ-03 | Expected completion date | View an In Progress report › choose tomorrow 5:00 PM › Save Date. Refresh. | It still shows tomorrow 5:00 PM. SQL: timeline is tomorrow 09:00:00 (UTC). | | |
| TZ-04 | Date filter | Reports › From date = To date = today › Search. | Every report sent today (Philippine time) is listed, including those sent between midnight and 8:00 AM. | | |
| TZ-05 | Other pages | Check times on Messages, announcement comments, Resident Feedback and a downloaded summary (Download Summary › Today › CSV). | All show Philippine time. "Today" contains today's reports. | | |
| TZ-06 | Database Check | Open admin/db_check.php. | The Time zones row is OK: "Stored in UTC, shown in Asia/Manila", and the newest report's shown time is right. | | |

If Database Check warns that reports are "in the future", the mobile API saves Philippine time: set CS_DB_TIMEZONE=Asia/Manila on the admin site.

## 4. Issue Map

Report locations within 60 m are one hotspot. The numbers on a hotspot, in the list and in View always match.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| MP-01 | Counts match View | For each place in Places with the most reports, note "N reports · M open", then click View. Click Open only. | The list shows exactly N reports, and Open only shows exactly M (Pending, In Progress or Overdue). | | |
| MP-02 | Hover every hotspot | With a mouse, point at every coloured spot, including spots close together and near the map's edges. Zoom in and out and repeat. | Each spot shows a box with the address, the total number of reports and the number per category, fully inside the map. Clicking a spot opens its report list. | | |
| MP-03 | Tap every hotspot | On a phone, tap each spot once, then the same spot again, then empty map. | First tap: the box with the numbers and "Tap again to see the reports". Second tap: the report list. Tapping empty map closes the box. | | |
| MP-04 | Menu above the map | On a phone or a window ≤1024 px wide, drag and zoom the Issue Map, then tap Menu. Repeat on the Dashboard map. | The menu covers the map completely, including the + / − buttons, and every item can be tapped. | | |
| MP-05 | Heat visible | Open the Issue Map and the Dashboard. | The coloured heat spots show on both maps. | | |

## 5. Admin account

The admin's email and name are changed with two SQL scripts in the database folder. Both work in MySQL Workbench's safe mode and can be run twice.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| AD-01 | Change the email | Run database/update_admin_email_2026_11.sql. Log out and log in with the new email. | The final SELECT shows brgyduljo.fatima@gmail.com. Login works with the new email and the same password; the old email no longer works. | | |
| AD-02 | Change the name | Run database/update_admin_name_2026_11.sql. Log out and log in. | The sidebar shows Duljo-Fatima Admin (initials DA) and the Dashboard greets "Duljo-Fatima!". A resident named Christille Dablo, if any, is not changed. | | |
| AD-03 | Forgot password | Login page › Forgot your password? › enter the new email. | The 6-digit code arrives at the new address. | | |

The codes are sent by the mobile API service. If its mail settings still use the old address, change them there.

## 6. Layout on every screen size

Pages should fit every screen from 320 px phones to large monitors, with the same look on iPhone, Android and computers.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| UI-01 | Nothing spills out | At 1440, 1024, 768, 390 and 320 px, open every page and a report's details panel. | No sideways scrolling of the page. Long emails and addresses wrap; wide tables scroll inside their card; buttons stay inside their cards. | | |
| UI-02 | Reports tabs on phones | Reports at ≤640 px, then on a tablet. | Phone: the six tabs show as a 3 × 2 grid with their numbers, no words cut in half. Tablet: the strip scrolls with the chosen tab in view. | | |
| UI-03 | Dropdowns | On iPhone, Android and a computer, open: Reports type and Sort by; Download Summary period and file type; Analytics filters; Messages › About; Mark as Duplicate › Same problem as. | The same white list with a check on the chosen option everywhere (no iPhone wheel). It opens upward near the bottom of the screen. The choice is used. Arrow keys, Enter and Esc work. | | |
| UI-04 | Required dropdown | Download Summary › Download without choosing a period. | A "please choose" message shows and nothing downloads. | | |
| UI-05 | Login on small screens | Open the login page on a phone, a 320 px phone and a tablet. Log in. | A blue header with clouds, skyline, badge and "Making Every Report Count", and the form in a white card over it. Fits a normal phone without scrolling. Same look on Forgot password. | | |
| UI-06 | Dashboard summary cards | Dashboard at 1440, 1024, 768, 390 and 320 px. | Desktop: five cards in a row. Tablet: two wide, then three. Phone: Total reports across the top, then two by two. Narrow cards are stacked and centred; wide cards are one centred row. | | |

## 7. Duplicate reports' expected completion date

A confirmed duplicate has no date of its own. It always uses its main report's expected completion date. Possible (unconfirmed) duplicates keep their own date.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| DT-01 | No date form on a duplicate | View a confirmed duplicate whose main report is In Progress. | No date input or Save Date. The section Expected completion date shows the main report's date, "Inherited from main report REP…" and Open main report. | | |
| DT-02 | Main date updates duplicates | View the main report › set a new date › Save Date. View the duplicate. | The duplicate shows the new date. SQL: both have the same timeline. | | |
| DT-03 | Server refuses a separate date | Browser console on Reports: fetch("update_report_timeline.php",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({reportID:"REP___",timeline:"2026-12-31T17:00"})}).then(r=>r.json()).then(console.log) with the duplicate's ID. | success: false and "… is a duplicate of report … Change report … instead." The date does not change. | | |
| DT-04 | Possible duplicates keep their date | View an In Progress report that is only suggested on Possible Duplicates › Save Date. | The date form is there and saving works. | | |

## 8. Automatic Overdue

An In Progress report becomes Overdue by itself when its expected completion date passes. The check runs on every admin page, every minute while a page is open, and from the scheduled job when nobody is logged in.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| OD-01 | Date passes | SQL: move an In Progress report's date 5 minutes into the past. Open any admin page. | The report is Overdue and in the Overdue tab. History says "Automatically marked Overdue because the expected completion date passed." The resident gets a notification. | | |
| OD-02 | Nobody logged in | Log out of the admin site. SQL: move an In Progress report's date into the past. Wait for the next scheduled run. | SQL shows STAT004 and the mobile app shows Overdue. The job's log says "overdue check: {"BRG…":["REP…"]}". | | |
| OD-03 | Without refreshing | Leave Reports › Overdue tab open. SQL: move an In Progress report's date into the past. Wait up to 1 minute. | The page refreshes by itself and the report appears. If a dialog or the details panel is open, a "Refresh the list" notice shows instead. | | |
| OD-04 | Accepted without a date | Accept a Pending report without an expected completion date. Open other pages. | It stays In Progress. | | |
| OD-05 | Resolved before the deadline | Resolve an In Progress report with a future date. SQL: move its date into the past. Refresh. | It stays Resolved. | | |
| OD-06 | Date extended in time | Set a date 2 minutes away, then change it to next week. Wait 3 minutes and refresh. | Still In Progress. | | |
| OD-07 | Overdue gets a new date | View an Overdue report › choose a future date › Save Date. | It goes back to In Progress and leaves the Overdue tab. | | |
| OD-08 | Overdue is resolved | Change Status › Resolved on an Overdue report. | It moves to Resolved and the Overdue count goes down by one. | | |
| OD-09 | Duplicates follow the main report | SQL: move the main report's date into the past and refresh. Then move only a duplicate's date into the past and refresh. | First: the main report and its confirmed duplicates are all Overdue. Second: the duplicate does not become Overdue on its own. | | |

OD-02 needs the scheduled job. Without it, Overdue still updates whenever an admin page is open.

## 9. Report counts

The Dashboard, the Reports tabs, the Issue Map and Analytics count every problem once, under its current status. Confirmed duplicates are not counted separately.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| CT-01 | Cards match Reports and the database | Note the Dashboard cards and every Reports tab number. Run the counting SQL. | All three agree. Total equals the All tab (it includes Rejected; the card says "incl. N rejected"). The note under Report summary says how many duplicates are not counted. | | |
| CT-02 | Counts follow changes | One at a time: a resident submits a report; accept one; mark one as a duplicate; resolve one; reject one. Check the Dashboard and Reports after each. | The right card and tab change by one each time. Marking a duplicate lowers the count by one. | | |
| CT-03 | Issue Map and Analytics | Compare Issue Map's "Based on N reports" and Analytics' totals with the counting SQL. | Neither includes confirmed duplicates. | | |

## 10. New reports needing attention

"N new reports need your attention" on the Dashboard and the number beside Reports in the menu count Pending reports that no admin has accepted, rejected or marked as a duplicate yet.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| NW-01 | Box and badge agree | Compare the Dashboard box, the menu badge and the Reports New tab. | All show the same number. Overdue reports are mentioned separately ("· N overdue") and not counted in it. | | |
| NW-02 | New report arrives | Leave the Dashboard open. A resident submits a report. Wait up to 1 minute. | Both numbers go up by one without reloading. If they were 0, "You are all caught up" changes to the attention box and the badge appears. | | |
| NW-03 | Report reviewed | Accept, reject or mark as duplicate one new report. Also just View another one. | Both numbers go down by one for the reviewed report. Viewing alone changes nothing. | | |
| NW-04 | Links | Click Review New Reports, the menu's Reports, and the "· N overdue" link. | The first two open the New tab; the overdue link opens the Overdue tab. | | |

## 11. Banning residents

Residents page has two lists: Residents and Banned Users. Banning keeps the account and everything the resident sent.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| BN-01 | Ban a resident | Residents › Ban User on Resident B › read the dialog › type a reason › Ban User. | "… was banned and moved to Banned Users…". Resident B leaves Residents (−1) and appears in Banned Users (+1) with the date, the admin who banned them and the reason. | | |
| BN-02 | Cancel | Ban User › Cancel. Unban User › Cancel. | Nothing changes. | | |
| BN-03 | Nothing deleted | After BN-01, check Resident B's reports, messages and comments. SQL: SELECT * FROM users WHERE userID = … | Everything is still there and the account exists. | | |
| BN-04 | Banned resident sends nothing | As Resident B in the app: submit a report, send a message, comment on an announcement, give feedback on a resolved report. | Each is refused with "Your CitiSense account has been banned by the barangay. Please contact your barangay office." Nothing new appears on the admin site. | | |
| BN-05 | Banned resident cannot log in | Log in to the app as Resident B. | Login is refused with the ban message. | | |
| BN-06 | Others not affected | Resident A2 (same name as A) and Resident A submit reports. The admin replies to Resident B in Messages and comments on an announcement. | All work. | | |
| BN-07 | Unban | Residents › Banned Users › Unban User on Resident B › confirm. Resident B submits a report in the app. | "The ban on … was lifted…". Resident B is back in Residents and can submit again. SQL: the ban row has liftedAt filled in. | | |
| BN-08 | Search and pages | Search by name, email and user ID in both lists. Go to page 2. | Each list searches only its own residents, and paging stays in the same list. | | |
| BN-09 | Only admins can ban | Logged out, call admin/user_ban.php. Logged in, try to ban the admin's own user ID from the browser console. | Both are refused (401, and "could not be found"). | | |
| BN-10 | Database Check | Open admin/db_check.php. | The row "Banned residents: database protection" is OK and lists the cs_ban_guard_* triggers. | | |

BN-05 works only after the mobile API adds the login check in REDESIGN_NOTES.md ("Banned residents"). Until then, set its Status to Blocked. In BN-04, if the app shows a general error instead of the ban message, report it to the app developers.

## 12. Resident records from Announcements and Messages

A resident's name or picture opens their record on the Residents page, found by user ID, with the row highlighted.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| RR-01 | From an announcement comment | Announcements › open comments › click a resident's name; go back and click their picture. Repeat on a reply. | The Residents page opens on the right page with that resident's row highlighted. | | |
| RR-02 | Same names | Click the comments of Resident A and Resident A2. | Each opens its own record (check the user ID on the highlighted row). | | |
| RR-03 | From Messages | Open Resident A's conversation › click the name and picture in the header, on one of their messages, and Open in Residents in Profile. Click a resident in the conversation list. | The first three open Resident A's record. The conversation list still opens the conversation. | | |
| RR-04 | Banned resident | Ban Resident A, then open their conversation in Messages. | A red Banned tag shows next to the name. The name, picture and "Open in Banned Users" open Banned Users with the row highlighted. | | |

## 13. Live counters in the menu

Menu badges update by themselves (every 20 seconds on Announcements, every minute elsewhere). Announcements, Messages and Resident Feedback go down when the items are really viewed. Reports and Possible Duplicates change only when the admin acts on a report, not by viewing the page.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| LC-01 | New comments raise the badge | Admin on the Dashboard. A resident comments on two announcements in the app. Wait 1 minute (no reload). | The Announcements badge goes up by 2. | | |
| LC-02 | Viewing lowers the badge | Open Announcements. Note the badge and each "N new". Open the comments of one announcement with new comments. | Its "N new" disappears and the menu badge goes down by that number at once, without reloading. Other announcements keep theirs. | | |
| LC-03 | Not counted before viewing | Open Announcements but do not open any comments. Switch to another browser tab for 1 minute, then reload. | The badges are unchanged: comments count as viewed only when opened and on screen. | | |
| LC-04 | New comment while comments are open | Keep an announcement's comments open. A resident comments on it in the app. Wait 20 seconds. | The comment appears once (no duplicate), and the badge does not go up (it was seen). | | |
| LC-05 | Messages badge | Admin on the Dashboard. Resident A sends a message in the app; wait 1 minute. Open Messages › Resident A's conversation. Resident A sends another message; wait 15 seconds. | The badge goes up without reloading, goes down when the conversation is opened, and the second message appears in the open conversation while the badge stays down. | | |
| LC-06 | Feedback badge | Admin on the Dashboard. A resident gives feedback on a resolved report; wait 1 minute. Open Resident Feedback. | The badge goes up without reloading, then goes to 0 on the Feedback page. | | |
| LC-07 | Reports and Possible Duplicates | Open Reports › New tab and Possible Duplicates; wait 1 minute on each. Then accept a new report, and mark a group on Possible Duplicates. | Viewing does not change either badge. Accepting lowers the Reports badge; deciding on the group lowers the Possible Duplicates badge. | | |
| LC-08 | Menu and page agree | Compare: Reports badge vs. the New tab count; Announcements badge vs. the sum of "N new"; Messages badge vs. unread conversations. | The numbers are the same. | | |

## 14. Dashboard full map

Open Full Map shows the dashboard map full screen over the dashboard.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| FM-01 | Opens over the dashboard | Dashboard › Issue map › Open Full Map. | The map fills the screen. The address is still dashboard.php and no new tab opens. | | |
| FM-02 | Map controls | In full screen: zoom with + / −, the mouse wheel and pinch (phone); drag the map. | All work. The hot spots and the map fill the whole screen (no grey areas). | | |
| FM-03 | Close | Close with the Close button. Open again and press Escape. | The dashboard is back, the map is its normal size with no grey areas, and the page scrolls normally. | | |
| FM-04 | Phones and tablets | At 390 and 768 px: open the full map, rotate the device, close it. | The map covers the top bar and menu, Close is visible, nothing behind it scrolls, and it resizes when rotated. | | |

## 15. Announcement comments

Live times, replies under the comment they answer, deleting a comment keeps its replies, and the admin's picture.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| AC-01 | Times update by themselves | Post a comment. Keep the page open 2 minutes without reloading. Hover over the time. | "Just now" changes to "1 minute ago", then "2 minutes ago". Hovering shows the exact date and time. | | |
| AC-02 | Times are right | A resident comments in the app. Check its time on the admin site, also after reloading. | "Just now" / minutes ago matching when it was posted, never a future time or a wrong hour. | | |
| AC-03 | Reply to a comment | Click Reply on a resident's top-level comment and post a reply. | The reply appears under that comment with "Replying to <name>". | | |
| AC-04 | Reply to a reply | Click Reply on a reply (2nd level), post; then reply to that reply (3rd and 4th level). | Each reply appears under the exact comment it answers (not at the top), with "Replying to <that person>". Deep levels stay readable on a phone. | | |
| AC-05 | Replies from the app | In the app, a resident replies to one of the replies. Keep the comments open 20 seconds. | The reply appears under the right comment, once. | | |
| AC-06 | Admin deletes a comment with replies | Delete one of the barangay's comments that has replies › read the confirmation › confirm. Reload. | The message says the replies will stay. Only that comment is removed; its replies stay in place and show "Replying to a comment that was removed". Same after reload and in the app. | | |
| AC-07 | Resident deletes a comment with replies | Keep the comments open. In the app, the resident deletes their comment that has replies. Wait 20 seconds (no reload). | The comment disappears; its replies stay with "Replying to a comment that was removed". The "N comments" text updates. | | |
| AC-08 | Label only when needed | Look at replies whose comment still exists, and delete a comment that has no replies. | "Replying to a comment that was removed" shows only on replies to deleted comments. A comment without replies just disappears. | | |
| AC-09 | Admin's picture | Settings › change the admin picture. Open Announcements. Then remove the picture (or use an admin with none). | The new picture shows beside all admin comments and replies, old ones too. With no picture, the megaphone icon shows. | | |
| AC-10 | Permissions | Look at the buttons on resident and barangay comments. | Barangay comments have Delete; residents' comments have only Hide / Show again. | | |

AC-07 depends on the app: if the app deletes the replies together with the comment, they cannot be shown. Report that to the app developers.

## 16. Resident Feedback list

New feedback appears on the Feedback page while it is open.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| FB-01 | New feedback while the page is open | Open Resident Feedback. A resident gives feedback in the app. Wait 1 minute (no reload). | It appears at the top with a New tag; the summary numbers update; the menu badge stays 0. Items already tagged New / Updated keep their tag. | | |
| FB-02 | Page in the background | Open Resident Feedback, switch to another tab, give feedback in the app, wait 1 minute, come back. | The list updates only after coming back (within a minute). | | |
| FB-03 | Buttons after an update | After FB-01, click View Report and Message Resident on the new item. | Both work. | | |

## 17. Download Summary and custom date range

Reports › Download Summary. Same counting as the Dashboard and Analytics: confirmed duplicates count with their main report, Blocked Drainage is left out, statuses are current.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| DS-01 | Predefined periods | Download Today, Last 3 months, Last 6 months and Last 12 months, each as PDF, Word and CSV. | Each downloads and opens, with the same layout as before. Totals match the Dashboard / Analytics for the same period; no Blocked Drainage reports. | | |
| DS-02 | Custom date option | Time period › Custom date range. Then choose Last 3 months again. | Start date and End date appear for the custom range and disappear for the other periods. | | |
| DS-03 | Custom range content | Custom date range Nov 1–Nov 30 (a month with reports) › CSV. Compare with the custom-range SQL. | "Custom Date Range", from Nov 1 12:00 AM to Nov 30 11:59 PM. Only reports dated within it are listed; totals, types, statuses and percentages match the SQL. | | |
| DS-04 | One day and edges | Start = End = a day with reports. Then a range ending the day before a report. | Only that day's reports (including late-evening ones). The report on the next day is not included. | | |
| DS-05 | Range with no reports | Choose dates with no reports. | The file downloads with total 0 and the "No reports were submitted…" message. | | |
| DS-06 | Invalid range | End date earlier than the start date › Download. Then leave a date empty › Download. Then fix the dates. | "The end date cannot be earlier than the start date." / "Please choose both a start date and an end date." and no download. After fixing, the message goes away and the file downloads. | | |
| DS-07 | All file types | Custom range as PDF, Word and CSV. | All open with the same layout as the other periods; the file name includes the dates. | | |
| DS-08 | Direct address | Open export_reports.php?period=custom&format=csv&start_date=2026-11-30&end_date=2026-11-01. | No file; the message "The end date cannot be earlier than the start date." | | |

## 18. Pop-up windows and report photos

Dialogs are centred boxes; report photos open in an overlay on the same page.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| PU-01 | Dialog size | At 1440 and 390 px open Download Summary, Reject report and a confirmation. | Each is a centred box (not full width, not a bottom sheet). Buttons stay visible; long content scrolls inside. | | |
| PU-02 | Escape closes the top window only | Open a report's details, then Reject. Press Escape twice. | The first Escape closes only the dialog; the second closes the details. | | |
| PU-03 | Report photo overlay | Report details › click the main photo, then Photo 2. Use the arrows, click outside, press Escape. Ctrl/Cmd-click a photo. | The photo opens over the page with correct proportions, inside the screen; arrows switch photos; each way closes it. Ctrl/Cmd-click opens a new tab. | | |
| PU-04 | Photos on Possible Duplicates | Possible Duplicates › click a report photo. | It opens in the same overlay. | | |

## 19. Compare possible duplicates side by side

In a possible duplicate's details, "Compare them side by side" opens a window with one column per chosen report.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| CP-01 | Open the comparison | Possible Duplicates › View Report on a report in a group › Compare them side by side. | A window opens over the page (same address). All reports of that group are ticked and each has a column: photo, status, type of issue, title, description, location, date reported, reported by (and target date if set). | | |
| CP-02 | Choose reports | Untick one report; tick a report under "Other possible duplicates"; untick all. | Its column disappears / appears. With none ticked: "Choose at least one report above." | | |
| CP-03 | Many reports | Tick 5 or more reports, at 1440 px and on a phone. | Columns keep their width; the row scrolls sideways; the page itself does not scroll sideways. | | |
| CP-04 | Photos | Click a photo in a column, then "Photo 2" if shown. Press Escape. | The photo opens in the overlay; Escape closes only the photo. | | |
| CP-05 | Close and back | Close with the X, with "Back to the report" and with Escape. Then reopen and click "Open this report" in another column. | Each closes the window and the report's details are still open. "Open this report" shows that report's details. | | |
| CP-06 | From other pages | Reports › View a report marked "This may be a duplicate" › Compare them side by side. | The same window opens on the Reports page with the group's reports. | | |

## 20. Analytics: reports over time by status

Analytics › Reports over time follows the Status filter.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| AN-01 | All statuses | Analytics with Status = All statuses. | Lines for All reports, Pending, In Progress, Resolved and Overdue, as before. | | |
| AN-02 | One status | Status = In Progress › Apply. Repeat for Pending, Resolved and Overdue. | Only that status's line, in its usual colour (same as its badge), with only its name in the legend, and the text "Number of In Progress reports submitted each day." | | |
| AN-03 | With dates | Choose a status and a date range › Apply. | Only that status's line, only within the dates; the filters keep their values. | | |

## 21. Everything else still works

Existing features should work as before.

| ID | Scenario | Steps | Expected result | Actual result | Status |
|---|---|---|---|---|---|
| OT-01 | Report actions | Accept, reject, restore, change status, resolve, set a date. | Each works, with the right status and a notification for the resident. | | |
| OT-02 | Download Summary | Download PDF, Word and CSV. | Each file downloads and opens. | | |
| OT-03 | Announcements | Create, edit and delete an announcement with pictures. Hide/show and reply to comments. | All work. | | |
| OT-04 | Messages | Send, reply to and delete messages. | All work, and the resident sees them in the app. | | |
| OT-05 | Settings and login | Change the admin picture and password. Use Forgot password. Log out. | All work. Database Check shows no failed rows. | | |
