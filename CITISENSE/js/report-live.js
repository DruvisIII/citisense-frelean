/* ==========================================================================
   CitiSense Admin — live report counts
   --------------------------------------------------------------------------
   Every 20 seconds (and when the tab becomes visible again) asks
   report_counts.php for the current counts. That request also runs the
   automatic Overdue check on the server. Then it updates, without a reload:
     [data-live-count="key"]   the number (keys: total, new, pending,
                               in-progress, overdue, resolved, rejected,
                               duplicates; menu badges also comments,
                               messages, feedback, possibleDuplicates;
                               Residents page: residents, banned)
     [data-live-show="key"]    shown only when that count is above 0
     [data-live-hide="key"]    hidden when that count is above 0
     [data-live-plural="key"]  data-one / data-many text
     [data-live-badge="key"]   menu badge, hidden at 0
   On the Reports page the list itself is refreshed when a report changed
   status (e.g. became Overdue), unless the administrator is busy with a
   report (details panel or a dialog open, or typing): then a notice with a
   Refresh button is shown instead.

   The same request returns the new announcement comments: the menu badge
   uses counts.comments, and every result is also sent to the page as the
   event "cs:live-data" (js/announcements.js updates its "N new" badges and
   open comment lists from it). Pages can push a fresher number with
   CitiSense.applyLiveCounts({ comments: 2 }) and ask for a check now with
   CitiSense.checkLive(). The check runs every 20 seconds on every page.
   The "new" (Reports) and "possibleDuplicates" numbers only go up here; they
   go down only after the administrator acts on a report (page reload).
   ========================================================================== */

(function () {
    "use strict";

    const INTERVAL = 20000;
    const ONLY_UP = ["new", "possibleDuplicates"];
    const source = document.getElementById("csReportCounts");
    let known = null;
    try {
        known = JSON.parse((source && source.textContent) || "null");
    } catch (error) {
        known = null;
    }
    if (!known) return;

    // Pages whose list follows report statuses: Reports, and the Leaderboard
    // (points change when a report is accepted, rejected or reopened).
    const onReportsPage = /\/(reports|leaderboard)\.php$/.test(window.location.pathname);
    // Rewards page: stock and claims change when residents redeem in the app.
    const onRewardsPage = /\/rewards\.php$/.test(window.location.pathname);
    let timer = 0;
    let busy = false;

    function apply(counts) {
        document.querySelectorAll("[data-live-count]").forEach((el) => {
            const value = counts[el.dataset.liveCount];
            if (typeof value === "number") el.textContent = value.toLocaleString("en-US");
        });
        document.querySelectorAll("[data-live-show]").forEach((el) => {
            const value = counts[el.dataset.liveShow];
            if (typeof value === "number") el.hidden = value <= 0;
        });
        document.querySelectorAll("[data-live-hide]").forEach((el) => {
            const value = counts[el.dataset.liveHide];
            if (typeof value === "number") el.hidden = value > 0;
        });
        document.querySelectorAll("[data-live-badge]").forEach((el) => {
            const value = counts[el.dataset.liveBadge];
            if (typeof value === "number") el.hidden = value <= 0;
        });
        document.querySelectorAll("[data-live-plural]").forEach((el) => {
            const value = counts[el.dataset.livePlural];
            if (typeof value === "number") el.textContent = value === 1 ? el.dataset.one : el.dataset.many;
        });
    }

    /*
     * New reports and possible duplicates only go UP automatically. They go
     * down when the administrator acts on a report (the page then reloads
     * with the new numbers), never by themselves (e.g. when the automatic
     * Overdue check changes a Pending report).
     */
    function keepOnlyUp(before, next) {
        const result = Object.assign({}, next);
        ONLY_UP.forEach((key) => {
            if (typeof before[key] === "number" && typeof result[key] === "number") {
                result[key] = Math.max(before[key], result[key]);
            }
        });
        return result;
    }

    function changed(a, b) {
        return ["pending", "in-progress", "overdue", "resolved", "rejected", "total"].some((key) => a[key] !== b[key]);
    }

    /* The administrator is in the middle of something: do not reload. */
    function isBusy() {
        if (document.querySelector(".cs-drawer.is-open, .cs-modal.is-open, .cs-dropdown.is-open")) return true;
        const active = document.activeElement;
        return !!(active && active.matches && active.matches("input, textarea, select, [contenteditable]"));
    }

    function showRefreshNotice(text) {
        if (document.getElementById("csLiveNotice")) return;
        const box = document.createElement("div");
        box.id = "csLiveNotice";
        box.className = "cs-alert cs-alert-info cs-live-notice";
        box.setAttribute("role", "status");
        const icon = document.createElement("i");
        icon.className = "bi bi-arrow-repeat";
        icon.setAttribute("aria-hidden", "true");
        const body = document.createElement("div");
        body.className = "cs-alert-body";
        body.textContent = text || "Some reports changed status (for example, they became Overdue). ";
        const button = document.createElement("button");
        button.type = "button";
        button.className = "cs-btn cs-btn-secondary cs-btn-sm";
        button.textContent = "Refresh the list";
        button.addEventListener("click", () => window.location.reload());
        body.appendChild(button);
        box.append(icon, body);
        const main = document.getElementById("main-content");
        if (main) main.insertBefore(box, main.children[1] || null);
    }

    async function check() {
        if (busy || document.hidden) return;
        busy = true;
        try {
            const response = await fetch("report_counts.php", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                cache: "no-store"
            });
            if (!response.ok) return;
            const data = await response.json();
            if (!data || !data.success || !data.counts) return;

            const before = known;
            known = keepOnlyUp(before, data.counts);
            apply(known);
            document.dispatchEvent(new CustomEvent("cs:live-data", { detail: data }));

            if (onReportsPage && changed(before, known)) {
                if (isBusy()) showRefreshNotice();
                else window.location.reload(); // same address: same tab, filters, page and open report
            } else if (onRewardsPage && typeof known.rewardClaims === "number" && before.rewardClaims !== known.rewardClaims) {
                if (isBusy()) showRefreshNotice("Residents claimed rewards: the stock changed. ");
                else window.location.reload();
            }
        } catch (error) {
            /* offline or session ended: try again next time */
        } finally {
            busy = false;
        }
    }

    function start() {
        clearInterval(timer);
        timer = setInterval(check, INTERVAL);
    }

    /* A page knows a fresher number (e.g. comments just viewed): show it at once. */
    window.CitiSense = window.CitiSense || {};
    window.CitiSense.applyLiveCounts = function (partial) {
        known = keepOnlyUp(known, Object.assign({}, known, partial || {}));
        apply(known);
    };
    window.CitiSense.checkLive = function () {
        check();
        start();
    };

    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            check();
            start();
        }
    });

    start();
})();
