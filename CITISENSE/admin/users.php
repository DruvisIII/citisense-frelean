<?php
/*
 * CitiSense admin — Residents.
 *
 * Two lists:
 *   Residents      residents who are not banned (default)
 *   Banned Users   residents with an active ban (?view=banned)
 *
 * users.php?user=USR001 opens the list that contains that resident (by
 * their user ID, never by name), on the right page, and highlights the
 * row. Announcements and Messages link here from residents' names and
 * pictures.
 *
 * Ban / Unban: admin/user_ban.php (partial/bans.php). Nothing is deleted.
 */

session_start();

require_once __DIR__ . "/../config/database.php";

if (!isset($_SESSION["admin_id"])) {
    header("Location: login.php");
    exit;
}

$barangayID = (string) ($_SESSION["barangay_id"] ?? "");

if ($barangayID === "") {
    die("Barangay ID is missing from the session.");
}

require_once __DIR__ . "/partial/helpers.php";
require_once __DIR__ . "/partial/schema.php";
require_once __DIR__ . "/partial/bans.php";

$bansReady = csEnsureSchema($conn);

/*
|--------------------------------------------------------------------------
| INPUTS
|--------------------------------------------------------------------------
*/

$view = ($_GET["view"] ?? "") === "banned" ? "banned" : "residents";
$search = mb_substr(trim((string) ($_GET["search"] ?? "")), 0, 100);
$page = max(1, (int) ($_GET["page"] ?? 1));
$limit = 8;
$focusUser = mb_substr(trim((string) ($_GET["user"] ?? "")), 0, 50);

/* Active ban of a resident (same rule everywhere: liftedAt IS NULL). */
$bannedSQL = csBannedSQL($bansReady);
$viewSQL = [
    "residents" => "NOT " . $bannedSQL,
    "banned" => $bannedSQL,
];
$orderSQL = [
    "residents" => "u.dateJoined DESC, u.userID DESC",
    "banned" => "(SELECT MAX(b2.bannedAt) FROM user_bans b2 WHERE b2.userID = u.userID AND b2.liftedAt IS NULL) DESC, u.userID DESC",
];
if (!$bansReady) {
    $orderSQL["banned"] = $orderSQL["residents"];
}

/*
|--------------------------------------------------------------------------
| OPEN ONE RESIDENT (?user=ID): the right list and page, highlighted
|--------------------------------------------------------------------------
*/

$focusFound = false;

if ($focusUser !== "") {
    $stmt = $conn->prepare(
        "SELECT u.userID, " . $bannedSQL . " AS isBanned
         FROM users u
         WHERE u.userID = ? AND u.barangayID = ? AND u.role = 'resident'
         LIMIT 1"
    );
    $stmt->bind_param("ss", $focusUser, $barangayID);
    $stmt->execute();
    $focusRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($focusRow) {
        $focusFound = true;
        $view = (int) $focusRow["isBanned"] === 1 ? "banned" : "residents";
        $search = "";

        // Position of the resident in that list, to open the right page.
        $stmt = $conn->prepare(
            "SELECT u.userID FROM users u
             WHERE u.barangayID = ? AND u.role = 'resident' AND " . $viewSQL[$view] . "
             ORDER BY " . $orderSQL[$view]
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $orderedIDs = array_map("strval", array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), "userID"));
        $stmt->close();

        $position = array_search((string) $focusRow["userID"], $orderedIDs, true);
        $page = $position === false ? 1 : intdiv((int) $position, $limit) + 1;
    }
}

/*
|--------------------------------------------------------------------------
| COUNTS (both lists, for the tabs)
|--------------------------------------------------------------------------
*/

$listCounts = csResidentCounts($conn, $barangayID, $bansReady); // also refreshed by js/report-live.js
$residentCount = (int) ($listCounts["residents"] ?? 0);
$bannedCount = (int) ($listCounts["banned"] ?? 0);

/*
|--------------------------------------------------------------------------
| LIST (search: user ID, first name, last name, email)
|--------------------------------------------------------------------------
*/

$where = "u.barangayID = ? AND u.role = 'resident' AND " . $viewSQL[$view];
$types = "s";
$params = [$barangayID];

if ($search !== "") {
    $pattern = "%" . $search . "%";
    $where .= " AND (CAST(u.userID AS CHAR) LIKE ? OR u.firstName LIKE ? OR u.lastName LIKE ? OR u.email LIKE ?)";
    $types .= "ssss";
    array_push($params, $pattern, $pattern, $pattern, $pattern);
}

$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM users u WHERE " . $where);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$totalUsers = (int) ($stmt->get_result()->fetch_assoc()["total"] ?? 0);
$stmt->close();

$totalPages = max(1, (int) ceil($totalUsers / $limit));
$page = min($page, $totalPages);
$offset = ($page - 1) * $limit;

$stmt = $conn->prepare(
    "SELECT u.userID, u.firstName, u.lastName, u.email, u.contactNo, u.profilePic, u.dateJoined
     FROM users u
     WHERE " . $where . "
     ORDER BY " . $orderSQL[$view] . "
     LIMIT ? OFFSET ?"
);
$listTypes = $types . "ii";
$listParams = [...$params, $limit, $offset];
$stmt->bind_param($listTypes, ...$listParams);
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$bans = $view === "banned" ? csBannedUsers($conn, $barangayID) : [];

$showingFrom = $totalUsers > 0 ? $offset + 1 : 0;
$showingTo = min($offset + $limit, $totalUsers);
$baseQuery = ["view" => $view === "banned" ? "banned" : "", "search" => $search];

$pageTitle = $view === "banned" ? "Banned Users" : "Residents";
$pageStyles = ["users.css"];
include __DIR__ . "/partial/head.php";
?>
<body>

<?php include __DIR__ . "/partial/sidebar.php"; ?>

<main class="cs-main" id="main-content">

    <header class="cs-page-header">
        <div>
            <h1>Residents</h1>
            <p>People in your barangay who signed up for the CitiSense app. Banned residents are listed separately.</p>
        </div>
        <div class="users-total">
            <span class="cs-icon-circle"><i class="bi bi-people" aria-hidden="true"></i></span>
            <span>
                <strong data-live-count="residents"><?= number_format($residentCount) ?></strong>
                active <span data-live-plural="residents" data-one="resident" data-many="residents"><?= $residentCount === 1 ? "resident" : "residents" ?></span>
            </span>
        </div>
    </header>

    <?php if (!$bansReady): ?>
        <?= csSchemaNotice() ?>
    <?php endif; ?>

    <?php if ($focusUser !== "" && !$focusFound): ?>
        <div class="cs-alert cs-alert-warning" role="alert">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <div class="cs-alert-body">This resident could not be found in your barangay.</div>
        </div>
    <?php endif; ?>

    <section class="cs-card" data-keep-place>
        <nav class="users-tabs" aria-label="Lists of residents">
            <a href="<?= csEscape(csUrl("users.php", ["search" => $search])) ?>"
               class="users-tab<?= $view === "residents" ? " is-active" : "" ?>"<?= $view === "residents" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-people" aria-hidden="true"></i> Residents
                <span class="users-tab-count" data-live-count="residents"><?= number_format($residentCount) ?></span>
            </a>
            <a href="<?= csEscape(csUrl("users.php", ["view" => "banned", "search" => $search])) ?>"
               class="users-tab is-banned<?= $view === "banned" ? " is-active" : "" ?>"<?= $view === "banned" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-slash-circle" aria-hidden="true"></i> Banned Users
                <span class="users-tab-count" data-live-count="banned"><?= number_format($bannedCount) ?></span>
            </a>
        </nav>

        <form method="GET" action="users.php" class="users-search" role="search">
            <?php if ($view === "banned"): ?>
                <input type="hidden" name="view" value="banned">
            <?php endif; ?>
            <div class="cs-field">
                <label class="cs-label" for="userSearch"><?= $view === "banned" ? "Search banned users" : "Search residents" ?></label>
                <div class="users-search-row">
                    <div class="cs-input-icon">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input
                            type="search"
                            id="userSearch"
                            name="search"
                            class="cs-input"
                            placeholder="Type a name, email or user ID…"
                            value="<?= csEscape($search) ?>"
                            autocomplete="off"
                        >
                    </div>
                    <button type="submit" class="cs-btn cs-btn-primary">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        Search
                    </button>
                    <?php if ($search !== ""): ?>
                        <a href="<?= csEscape(csUrl("users.php", ["view" => $baseQuery["view"]])) ?>" class="cs-btn cs-btn-ghost">Clear</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <?php if ($users): ?>
            <div class="cs-table-wrap">
                <table class="cs-table cs-table-stack users-table">
                    <thead>
                        <tr>
                            <th scope="col">Resident</th>
                            <th scope="col">Email</th>
                            <th scope="col">Contact number</th>
                            <th scope="col"><?= $view === "banned" ? "Banned" : "Date joined" ?></th>
                            <th scope="col"><span class="cs-sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $user): ?>
                            <?php
                            $id = (string) $user["userID"];
                            $profilePic = trim((string) ($user["profilePic"] ?? ""));
                            $profileImageSrc = $profilePic !== "" ? csMediaUrl($profilePic) : "";
                            $fullName = trim(($user["firstName"] ?? "") . " " . ($user["lastName"] ?? ""));
                            $displayName = $fullName !== "" ? $fullName : "Resident " . $id;
                            $initials = strtoupper(mb_substr($user["firstName"] ?? "?", 0, 1) . mb_substr($user["lastName"] ?? "", 0, 1));
                            $ban = $bans[$id] ?? null;
                            $isFocus = $focusFound && $id === $focusUser;
                            ?>
                            <tr id="user-<?= csEscape($id) ?>" class="<?= $isFocus ? "is-highlighted" : "" ?>"<?= $isFocus ? ' data-focus-row tabindex="-1"' : "" ?>>
                                <td data-label="">
                                    <div class="user-cell">
                                        <span class="cs-avatar user-avatar">
                                            <?php if ($profileImageSrc !== ""): ?>
                                                <img src="<?= csEscape($profileImageSrc) ?>" alt="">
                                            <?php else: ?>
                                                <?= csEscape($initials) ?>
                                            <?php endif; ?>
                                        </span>
                                        <div>
                                            <span class="cs-cell-strong"><?= csEscape($displayName) ?></span>
                                            <span class="cs-cell-sub">ID <?= csEscape($id) ?></span>
                                            <?php if ($ban): ?>
                                                <span class="users-banned-tag"><i class="bi bi-slash-circle" aria-hidden="true"></i> Banned</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Email">
                                    <?php if (!empty($user["email"])): ?>
                                        <a href="mailto:<?= csEscape($user["email"]) ?>" class="users-link"><?= csEscape($user["email"]) ?></a>
                                    <?php else: ?>
                                        <span class="cs-subtle">Not provided</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Contact number">
                                    <?= !empty($user["contactNo"]) ? csEscape($user["contactNo"]) : '<span class="cs-subtle">Not provided</span>' ?>
                                </td>
                                <?php if ($view === "banned"): ?>
                                    <td data-label="Banned">
                                        <?php if ($ban): ?>
                                            <span class="users-ban-date"><?= csEscape(csDate($ban["bannedAt"], "M j, Y · g:i A", "—")) ?></span>
                                            <?php $by = trim(($ban["byFirst"] ?? "") . " " . ($ban["byLast"] ?? "")); ?>
                                            <?php if ($by !== ""): ?>
                                                <span class="cs-cell-sub">by <?= csEscape($by) ?></span>
                                            <?php endif; ?>
                                            <?php if (trim((string) ($ban["reason"] ?? "")) !== ""): ?>
                                                <span class="users-ban-reason">“<?= csEscape($ban["reason"]) ?>”</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                <?php else: ?>
                                    <td data-label="Date joined">
                                        <?= csEscape(csDate($user["dateJoined"], "M j, Y", "—")) ?>
                                    </td>
                                <?php endif; ?>
                                <td data-label="" class="users-actions">
                                    <div class="users-action-row">
                                        <a href="<?= csEscape(csUrl("messages.php", ["user" => $id])) ?>" class="cs-btn cs-btn-secondary cs-btn-sm"
                                           aria-label="Message <?= csEscape($displayName) ?>">
                                            <i class="bi bi-chat-dots" aria-hidden="true"></i> Message
                                        </a>
                                        <?php if ($view === "banned"): ?>
                                            <button type="button" class="cs-btn cs-btn-primary cs-btn-sm" data-unban="<?= csEscape($id) ?>" data-name="<?= csEscape($displayName) ?>"
                                                    aria-label="Unban <?= csEscape($displayName) ?>">
                                                <i class="bi bi-unlock" aria-hidden="true"></i> Unban User
                                            </button>
                                        <?php elseif ($bansReady): ?>
                                            <button type="button" class="cs-btn cs-btn-danger-outline cs-btn-sm" data-ban="<?= csEscape($id) ?>" data-name="<?= csEscape($displayName) ?>"
                                                    aria-label="Ban <?= csEscape($displayName) ?>">
                                                <i class="bi bi-slash-circle" aria-hidden="true"></i> Ban User
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="cs-card-footer">
                <span>Showing <?= $showingFrom ?>–<?= $showingTo ?> of <?= number_format($totalUsers) ?> <?= $view === "banned" ? "banned users" : "residents" ?></span>

                <?php if ($totalPages > 1): ?>
                    <nav class="cs-pagination" aria-label="Pages">
                        <a
                            class="cs-page-btn<?= $page <= 1 ? " is-disabled" : "" ?>"
                            href="<?= csEscape(csUrl("users.php", array_merge($baseQuery, ["page" => $page - 1]))) ?>"
                            <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                        ><i class="bi bi-chevron-left" aria-hidden="true"></i> Previous</a>

                        <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                            <a
                                class="cs-page-btn<?= $i === $page ? " is-active" : "" ?>"
                                href="<?= csEscape(csUrl("users.php", array_merge($baseQuery, ["page" => $i]))) ?>"
                                aria-label="Page <?= $i ?>"
                                <?= $i === $page ? 'aria-current="page"' : "" ?>
                            ><?= $i ?></a>
                        <?php endfor; ?>

                        <a
                            class="cs-page-btn<?= $page >= $totalPages ? " is-disabled" : "" ?>"
                            href="<?= csEscape(csUrl("users.php", array_merge($baseQuery, ["page" => $page + 1]))) ?>"
                            <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                        >Next <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                    </nav>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="cs-empty">
                <span class="cs-empty-icon"><i class="bi <?= $view === "banned" ? "bi-slash-circle" : "bi-people" ?>" aria-hidden="true"></i></span>
                <?php if ($search !== ""): ?>
                    <h3>Nobody found</h3>
                    <p>No <?= $view === "banned" ? "banned user" : "resident" ?> matches “<?= csEscape($search) ?>”. Check the spelling or try another name.</p>
                    <a href="<?= csEscape(csUrl("users.php", ["view" => $baseQuery["view"]])) ?>" class="cs-btn cs-btn-secondary">Clear Search</a>
                <?php elseif ($view === "banned"): ?>
                    <h3>No banned users</h3>
                    <p>Residents you ban will be listed here. You can lift a ban at any time.</p>
                <?php else: ?>
                    <h3>No residents yet</h3>
                    <p>No residents have signed up yet. They will appear here after they create an account in the CitiSense app.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php include __DIR__ . "/partial/footer.php"; ?>
</main>

<!-- BAN -->
<div class="cs-modal" id="banModal" role="dialog" aria-modal="true" aria-labelledby="banTitle">
    <div class="cs-modal-dialog">
        <form id="banForm" novalidate>
            <div class="cs-modal-body">
                <span class="cs-confirm-icon is-danger"><i class="bi bi-slash-circle" aria-hidden="true"></i></span>
                <h2 id="banTitle">Ban this resident?</h2>
                <p class="cs-muted" id="banText">
                    They will no longer be able to send reports, messages, comments or feedback.
                    Their account and everything they sent are kept, and you can lift the ban at any time.
                </p>
                <div class="cs-field">
                    <label class="cs-label" for="banReason">Reason <span class="cs-subtle">(optional, for the barangay's records)</span></label>
                    <textarea id="banReason" class="cs-textarea" rows="3" maxlength="500" placeholder="Example: Repeated offensive comments."></textarea>
                </div>
            </div>
            <div class="cs-modal-footer">
                <button type="button" class="cs-btn cs-btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="cs-btn cs-btn-danger" id="banSubmit">
                    <i class="bi bi-slash-circle" aria-hidden="true"></i> Ban User
                </button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . "/partial/scripts.php"; ?>
<script>
(function () {
    "use strict";
    const CS = window.CitiSense;
    const form = document.getElementById("banForm");
    const reason = document.getElementById("banReason");
    const submit = document.getElementById("banSubmit");
    let target = null;

    async function send(body) {
        const response = await fetch("user_ban.php", {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json" },
            body: JSON.stringify(body)
        });
        let data = null;
        try { data = await response.json(); } catch (error) { /* handled below */ }
        if (!response.ok || !data || !data.success) {
            throw new Error((data && data.message) || "Something went wrong. Please try again.");
        }
        return data;
    }

    // Stay on the same list and page; drop ?user= so the row is not looked for again.
    function reloadWith(message) {
        CS.flashAfterReload(message, "success");
        const url = new URL(window.location.href);
        url.searchParams.delete("user");
        window.location.replace(url.toString());
    }

    document.addEventListener("click", async (event) => {
        if (!(event.target instanceof Element)) return;

        const ban = event.target.closest("[data-ban]");
        if (ban) {
            target = { id: ban.dataset.ban, name: ban.dataset.name };
            form.reset();
            document.getElementById("banTitle").textContent = "Ban " + target.name + "?";
            CS.openModal("banModal");
            return;
        }

        const unban = event.target.closest("[data-unban]");
        if (unban) {
            const ok = await CS.confirm({
                title: "Lift the ban on " + unban.dataset.name + "?",
                message: "They will be moved back to the Residents list and can use their CitiSense account again.",
                confirmText: "Yes, Unban User",
                icon: "bi-unlock"
            });
            if (!ok) return;
            unban.disabled = true;
            try {
                const data = await send({ action: "unban", userID: unban.dataset.unban });
                reloadWith(data.message);
            } catch (error) {
                CS.toast(error.message, "error");
                unban.disabled = false;
            }
        }
    });

    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (!target) return;
        const label = submit.innerHTML;
        submit.disabled = true;
        submit.textContent = "Banning…";
        try {
            const data = await send({ action: "ban", userID: target.id, reason: reason.value.trim() });
            reloadWith(data.message);
        } catch (error) {
            CS.toast(error.message, "error");
            submit.disabled = false;
            submit.innerHTML = label;
        }
    });

    // Opened for one resident (?user=ID): bring the highlighted row into view.
    const focusRow = document.querySelector("[data-focus-row]");
    if (focusRow) {
        focusRow.scrollIntoView({ block: "center" });
        focusRow.focus({ preventScroll: true });
    }
})();
</script>

</body>
</html>
